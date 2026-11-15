<?php

namespace Proteo\DrupalBackend\Testing\Uploads;

use Proteo\DrupalBackend\Exceptions\Rejected;
use Proteo\DrupalBackend\Upload\Created;
use Proteo\DrupalBackend\Upload\DestinationWriter;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\Mime\MimeTypes;

/**
 * Records what an Upload would have sent instead of sending it. The real Upload and payload builder still run.
 *
 * @internal
 */
final class FakeDestinationClient implements DestinationWriter
{
    /** @var list<SentUpload> */
    private array $sent = [];

    /** @var list<array{field: string, filename: string, mime: string, size: int}> */
    private array $pendingFiles = [];

    private int $fileCount = 0;

    private ?Created $created = null;

    private string $destination = '';

    private string $upload = '';

    private string $baseUrl = 'https://drupal.test/jsonapi';

    /** @var list<array{upload: ?string, failure: callable(): never}> */
    private array $failures = [];

    /** @var list<array{upload: ?string, field: string, messages: array<string, list<string>>}> */
    private array $fileFailures = [];

    public function using(string $destination, string $upload, string $baseUrl): void
    {
        $this->destination = $destination;
        $this->upload = $upload;
        $this->baseUrl = $baseUrl;
        $this->pendingFiles = [];

        // Failures fire before anything is recorded.
        foreach ($this->failures as $failure) {
            if ($failure['upload'] === null || $failure['upload'] === $upload) {
                ($failure['failure'])();
            }
        }
    }

    /**
     * @param  callable(): never  $failure
     */
    public function failWith(callable $failure, ?string $upload): void
    {
        $this->failures[] = ['upload' => $upload, 'failure' => $failure];
    }

    /**
     * @param  array<string, list<string>>  $messages  By input key.
     */
    public function failOnFile(string $field, ?string $upload, array $messages): void
    {
        $this->fileFailures[] = ['upload' => $upload, 'field' => $field, 'messages' => $messages];
    }

    public function returns(Created $created): void
    {
        $this->created = $created;
    }

    /** @return list<SentUpload> */
    public function sent(): array
    {
        return $this->sent;
    }

    public function uploadFile(string $resource, string $field, string $filename, StreamInterface|string $contents): string
    {
        foreach ($this->fileFailures as $failure) {
            if ($failure['field'] === $field && ($failure['upload'] === null || $failure['upload'] === $this->upload)) {
                throw new Rejected($failure['messages'], ['destination' => $this->destination, 'fake' => true]);
            }
        }

        $extension = pathinfo($filename, PATHINFO_EXTENSION);

        $this->pendingFiles[] = [
            'field' => $field,
            'filename' => $filename,
            'mime' => MimeTypes::getDefault()->getMimeTypes(strtolower($extension))[0] ?? 'application/octet-stream',
            'size' => is_string($contents) ? strlen($contents) : (int) $contents->getSize(),
        ];

        return 'file-uuid-'.++$this->fileCount;
    }

    public function createResource(string $resource, array $document): array
    {
        $this->sent[] = new SentUpload(
            upload: $this->upload,
            destination: $this->destination,
            type: (string) ($document['data']['type'] ?? ''),
            attributes: $document['data']['attributes'] ?? [],
            relationships: $document['data']['relationships'] ?? [],
            files: $this->pendingFiles,
            langcode: isset($document['data']['attributes']['langcode']) ? (string) $document['data']['attributes']['langcode'] : null,
        );
        $this->pendingFiles = [];

        $uuid = (string) $document['data']['id'];
        $override = $this->created;
        $this->created = null;

        return $override === null
            ? ['data' => $document['data'] + ['links' => ['self' => ['href' => $this->resourceUrl($resource, $uuid)]]]]
            : array_replace_recursive($override->document, ['data' => ['id' => $override->uuid, 'links' => ['self' => ['href' => $override->url]]]]);
    }

    public function resourceUrl(string $resource, string $uuid): string
    {
        return "$this->baseUrl/$resource/$uuid";
    }
}
