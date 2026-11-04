<?php

namespace Proteo\DrupalBackend\Upload;

use Proteo\DrupalBackend\Exceptions\DrupalException;
use Psr\Http\Message\StreamInterface;

/**
 * What an Upload needs from a Destination: store files, create the resource, and say where it lives.
 * The HTTP client sends these to Drupal; a test recorder keeps them.
 *
 * @internal
 */
interface DestinationWriter
{
    /**
     * Stores a file as an unattached temporary upload for a file field.
     *
     * @param  string  $resource  The resource path, e.g. `node/submission`.
     * @return string The file's UUID, to reference from the resource created afterwards.
     *
     * @throws DrupalException
     */
    public function uploadFile(string $resource, string $field, string $filename, StreamInterface|string $contents): string;

    /**
     * Creates a resource, once.
     *
     * @param  array<string, mixed>  $document  The JSON:API document, i.e. `['data' => [...]]`, with `data.id` set.
     * @return array<string, mixed> The created document.
     *
     * @throws DrupalException
     */
    public function createResource(string $resource, array $document): array;

    /**
     * The URL a created resource lives at, for when the answer carries no self link.
     */
    public function resourceUrl(string $resource, string $uuid): string;
}
