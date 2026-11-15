<?php

namespace Proteo\DrupalBackend\Testing\Uploads;

/**
 * One Upload::send() as the fake saw it.
 */
final readonly class SentUpload
{
    /**
     * @param  class-string  $upload  The Upload class that sent it.
     * @param  string  $type  The JSON:API resource type, e.g. `node--submission`.
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $relationships  Including the stored files, by their fake UUIDs.
     * @param  ?string  $langcode  The language sent (also in `attributes`); null when none was.
     * @param  list<array{field: string, filename: string, mime: string, size: int}>  $files  In the order stored; `field` is the Drupal field.
     */
    public function __construct(
        public string $upload,
        public string $destination,
        public string $type,
        public array $attributes,
        public array $relationships,
        public array $files,
        public ?string $langcode = null,
    ) {}
}
