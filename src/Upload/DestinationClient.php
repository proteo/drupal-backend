<?php

namespace Proteo\DrupalBackend\Upload;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Client\DrupalResponse;
use Proteo\DrupalBackend\Descriptor\DestinationAuth;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalException;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Proteo\DrupalBackend\Exceptions\Rejected;
use Proteo\DrupalBackend\Exceptions\Unauthorised;
use Psr\Http\Message\StreamInterface;

/**
 * Writes to one Destination: authenticated JSON:API POSTs.
 *
 * A file is a temporary upload nothing refers to yet, so it is retried on transient failures. The
 * resource is never retried (a second POST could create it twice); when its outcome is uncertain it is
 * reconciled by reading it back under the UUID the caller chose.
 *
 * @internal
 */
class DestinationClient implements DestinationWriter
{
    /** Extra attempts for a file POST after a connection error, timeout or 5xx. */
    public const int FILE_RETRIES = 2;

    public const int RETRY_DELAY_MS = 200;

    /** The longest pause a 503's Retry-After is honoured for. */
    public const int MAX_RETRY_AFTER_SECONDS = 5;

    public function __construct(
        private readonly string $name,
        private readonly string $baseUrl,
        private readonly string $jsonapiPath,
        private readonly DestinationAuth $auth,
        private readonly DrupalClient $reader,
        private readonly int $timeout = 10,
        private readonly int $connectTimeout = 3,
    ) {}

    /**
     * Stores a file as an unattached temporary upload for a file field.
     *
     * @param  string  $resource  The resource path, e.g. `node/submission`.
     * @return string The file's UUID, to reference from the resource POSTed afterwards.
     *
     * @throws DrupalException
     */
    public function uploadFile(string $resource, string $field, string $filename, StreamInterface|string $contents): string
    {
        $url = $this->url("$resource/$field");
        // Quotes and line breaks would end the header value early.
        $safeName = str_replace(['"', '\\', "\r", "\n"], '_', $filename);

        // Rebuilt for every attempt: a sent request forgets its body, and a stream has been read to its end.
        $request = function () use ($safeName, $contents): PendingRequest {
            if ($contents instanceof StreamInterface && $contents->isSeekable()) {
                $contents->rewind();
            }

            return $this->auth->applyTo(Http::withHeaders([
                'Accept' => 'application/vnd.api+json',
                'Content-Disposition' => 'file; filename="'.$safeName.'"',
            ]))->withBody($contents, 'application/octet-stream');
        };

        $response = $this->post($request, $url, self::FILE_RETRIES, $field);

        return $this->identified($response, $url);
    }

    /**
     * Creates a resource, once.
     *
     * @param  array<string, mixed>  $document  The JSON:API document, i.e. `['data' => [...]]`, with `data.id` set.
     * @return array<string, mixed> The created document, as returned by the POST or, after an uncertain outcome, read back.
     *
     * @throws DrupalException
     */
    public function createResource(string $resource, array $document): array
    {
        $url = $this->url($resource);

        $body = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $request = fn (): PendingRequest => $this->auth->applyTo(Http::withHeaders(['Accept' => 'application/vnd.api+json']))
            ->withBody($body, 'application/vnd.api+json');

        try {
            $response = $this->post($request, $url, 0);
        } catch (DrupalException $e) {
            if (! $this->isUncertain($e)) {
                throw $e;
            }

            return $this->reconcile($resource, (string) ($document['data']['id'] ?? ''), $e);
        }

        $this->identified($response, $url);

        return $response->json();
    }

    /**
     * Reads a created resource back with the destination's credentials.
     *
     * @throws DrupalException
     */
    public function item(string $resource, string $uuid): DrupalResponse
    {
        return $this->reader->item($resource, $uuid);
    }

    /**
     * Where a created resource lives, for when Drupal's response carries no link.
     */
    public function resourceUrl(string $resource, string $uuid): string
    {
        return $this->url("$resource/$uuid");
    }

    private function url(string $path): string
    {
        return $this->baseUrl.$this->jsonapiPath.'/'.ltrim($path, '/');
    }

    /**
     * Whether the resource may exist although the POST failed: it was sent but never answered, or the UUID is taken.
     */
    private function isUncertain(DrupalException $e): bool
    {
        $status = $e->context()['status'] ?? null;

        return match (true) {
            $e instanceof DrupalUnavailable => ! in_array($status, [405, 429], true),
            $e instanceof DrupalBadResponse => $status === 409,
            default => false,
        };
    }

    /**
     * One read of the UUID the POST used: it tells whether the resource exists.
     *
     * @return array<string, mixed>
     *
     * @throws DrupalException
     */
    private function reconcile(string $resource, string $uuid, DrupalException $cause): array
    {
        $context = ['destination' => $this->name, 'uuid' => $uuid, 'after' => $cause->context()];

        try {
            $document = $this->reader->item($resource, $uuid)->document->payload;
        } catch (DrupalNotFound $e) {
            // 404: it was never created. 403: this user cannot see it, so the outcome is unknown.
            throw ($e->context()['status'] ?? null) === 403
                ? new Unauthorised($context + ['reason' => 'reconcile refused', 'status' => 403], $e)
                : new DrupalUnavailable($context + ['reason' => 'not created'], $cause);
        } catch (DrupalException $e) {
            throw new DrupalUnavailable($context + ['reason' => 'outcome unknown', 'error' => $e->getMessage()], $e);
        }

        if (($document['data']['id'] ?? null) !== $uuid) {
            throw new DrupalUnavailable($context + ['reason' => 'outcome unknown'], $cause);
        }

        return $document;
    }

    /**
     * Sends the request, retrying transient failures up to `$retries` more times.
     *
     * @param  callable(): PendingRequest  $request  Builds the request afresh for each attempt.
     * @param  ?string  $field  The Drupal field a file goes to, to key a 422 that names no field.
     *
     * @throws DrupalException
     */
    private function post(callable $request, string $url, int $retries, ?string $field = null): Response
    {
        $started = hrtime(true);

        for ($attempt = 1; ; $attempt++) {
            $context = ['destination' => $this->name, 'method' => 'POST', 'url' => $url, 'attempts' => $attempt];
            $hasRetry = $attempt <= $retries;
            $delayMs = self::RETRY_DELAY_MS;

            try {
                $response = $request()->connectTimeout($this->connectTimeout)->timeout($this->timeout)->post($url);
            } catch (ConnectionException $e) {
                if ($hasRetry) {
                    Sleep::usleep($delayMs * 1000);

                    continue;
                }

                throw new DrupalUnavailable($context + ['status' => null, 'duration_ms' => $this->elapsedSince($started), 'error' => $e->getMessage()], $e);
            }

            if ($response->successful()) {
                return $response;
            }

            if ($hasRetry && $response->serverError()) {
                if ($response->status() === 503 && is_numeric($retryAfter = $response->header('Retry-After'))) {
                    $delayMs = max(0, min((int) $retryAfter, self::MAX_RETRY_AFTER_SECONDS)) * 1000;
                }

                Sleep::usleep($delayMs * 1000);

                continue;
            }

            // Drupal's own reasons for refusing are worth logging; the credentials and submitted text never are.
            throw $this->failure($response, $context + ['status' => $response->status(), 'duration_ms' => $this->elapsedSince($started), 'errors' => $response->json('errors')], $field);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function failure(Response $response, array $context, ?string $field): DrupalException
    {
        $status = $response->status();

        return match (true) {
            $status === 401, $status === 403 => new Unauthorised($context),
            $status === 422 => new Rejected($this->messages($response->json('errors'), $field), $context),
            // 405 is JSON:API in read-only mode.
            $status === 405, $status === 429, $status >= 500 => new DrupalUnavailable($context),
            default => new DrupalBadResponse($context),
        };
    }

    /**
     * Drupal's validation errors by the Drupal field their pointer names; `''` holds those naming none, unless
     * `$field` says which field they are about.
     *
     * @return array<string, list<string>>
     */
    private function messages(mixed $errors, ?string $field): array
    {
        $messages = [];

        foreach (is_array($errors) ? $errors : [] as $error) {
            $pointer = $error['source']['pointer'] ?? null;
            $name = is_string($pointer) && preg_match('#^/data/(?:attributes|relationships)/([^/]+)#', $pointer, $match) === 1 ? $match[1] : ($field ?? '');
            $detail = (string) ($error['detail'] ?? $error['title'] ?? 'The value is not valid.');

            // Drupal prefixes the message with the field's label or name.
            $messages[$name][] = $name !== '' && str_starts_with($detail, "$name: ") ? substr($detail, strlen($name) + 2) : $detail;
        }

        return $messages === [] ? ['' => ['The value is not valid.']] : $messages;
    }

    /**
     * @return string The UUID in `data.id`.
     */
    private function identified(Response $response, string $url): string
    {
        $id = $response->json('data.id');

        return is_string($id) && $id !== ''
            ? $id
            : throw new DrupalBadResponse(['destination' => $this->name, 'method' => 'POST', 'url' => $url, 'status' => $response->status(), 'reason' => 'missing data.id']);
    }

    private function elapsedSince(int|float $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
