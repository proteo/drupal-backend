<?php

namespace Proteo\DrupalBackend\Upload;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Client\DrupalResponse;
use Proteo\DrupalBackend\Descriptor\DestinationAuth;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Psr\Http\Message\StreamInterface;

/**
 * Writes to one Destination: authenticated JSON:API POSTs, one attempt each.
 *
 * Reads (reconciling, probing) go through an authenticated DrupalClient that never retries.
 *
 * @internal
 */
class DestinationClient
{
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
     * @throws \Exception
     */
    public function uploadFile(string $resource, string $field, string $filename, StreamInterface|string $contents): string
    {
        $url = $this->url("$resource/$field");
        // Quotes and line breaks would end the header value early.
        $safeName = str_replace(['"', '\\', "\r", "\n"], '_', $filename);

        $request = $this->auth->applyTo(Http::withHeaders([
            'Accept' => 'application/vnd.api+json',
            'Content-Disposition' => 'file; filename="'.$safeName.'"',
        ]))->withBody($contents, 'application/octet-stream');

        return $this->identified($this->post($request, $url), $url);
    }

    /**
     * Creates a resource.
     *
     * @param  array<string, mixed>  $document  The JSON:API document, i.e. `['data' => [...]]`.
     * @return array<string, mixed> The created document.
     *
     * @throws \Exception
     */
    public function createResource(string $resource, array $document): array
    {
        $url = $this->url($resource);

        $request = $this->auth->applyTo(Http::withHeaders(['Accept' => 'application/vnd.api+json']))
            ->withBody(json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/vnd.api+json');

        $this->identified($response = $this->post($request, $url), $url);

        return $response->json();
    }

    /**
     * Reads a created resource back with the destination's credentials.
     *
     * @throws \Exception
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
     * @throws \Exception
     */
    private function post(PendingRequest $request, string $url): Response
    {
        $started = hrtime(true);
        $context = ['destination' => $this->name, 'method' => 'POST', 'url' => $url, 'attempts' => 1];

        try {
            $response = $request->connectTimeout($this->connectTimeout)->timeout($this->timeout)->post($url);
        } catch (ConnectionException $e) {
            throw new DrupalUnavailable($context + ['status' => null, 'duration_ms' => $this->elapsedSince($started), 'error' => $e->getMessage()], $e);
        }

        if ($response->successful()) {
            return $response;
        }

        // Drupal's own reasons for refusing are worth logging; the credentials never are.
        $context += ['status' => $response->status(), 'duration_ms' => $this->elapsedSince($started), 'errors' => $response->json('errors')];

        // 405 is JSON:API in read-only mode.
        throw $response->status() === 405 || $response->status() === 429 || $response->serverError()
            ? new DrupalUnavailable($context)
            : new DrupalBadResponse($context);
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
