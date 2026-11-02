<?php

namespace Proteo\DrupalBackend\Upload;

/**
 * The resource an Upload created.
 */
final readonly class Created
{
    /**
     * @param  string  $uuid  The UUID the package generated and Drupal confirmed.
     * @param  string  $url  The resource's JSON:API `links.self`; not a frontend URL.
     * @param  array<string, mixed>  $document  The raw response document.
     */
    public function __construct(
        public string $uuid,
        public string $url,
        public array $document = [],
    ) {}
}
