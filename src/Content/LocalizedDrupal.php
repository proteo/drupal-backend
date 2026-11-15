<?php

namespace Proteo\DrupalBackend\Content;

use Closure;
use Proteo\DrupalBackend\Cache\CachedDrupal;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Client\DrupalResponse;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;

/**
 * Content of any type fetched in the locale one ContentLocale gives it: through the type's fetch prefix, an item
 * looked up under that language's alias prefix, a list restricted to it (ADR 0009), and every document recorded
 * with the mapper as fetched for it, so foreign entities are flagged. Callers never pass a language.
 *
 * The content fetcher passes cached clients, `drupal:validate` uncached ones.
 */
final readonly class LocalizedDrupal
{
    private ItemLookup $lookup;

    /**
     * @param  Closure(ContentType, string): (CachedDrupal|DrupalClient)  $drupalFor  The client of a type's Source under a fetch prefix.
     */
    public function __construct(
        private Closure $drupalFor,
        private ContentMapper $content,
        public ContentLocale $locale,
    ) {
        $this->lookup = new ItemLookup($this->client(...));
    }

    /**
     * @param  array<string, string>  $wildcards  Wildcard name to value; every wildcard of the type's path structure is required.
     *
     * @throws DrupalNotFound When the alias does not resolve to a resource of the type.
     */
    public function item(ContentType $type, string $alias, array $wildcards = []): DrupalResponse
    {
        return $this->fetched($type, $this->lookup->byAlias($type, $alias, $wildcards, $this->locale->for($type)));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function find(ContentType $type, string $uuid, array $query = []): DrupalResponse
    {
        return $this->fetched($type, $this->client($type)->item($type->collectionPath, $uuid, $query));
    }

    /**
     * One page of the type's native collection; a localized type's lists hold only entities served in the locale.
     *
     * @param  array<string, mixed>  $query
     */
    public function collection(ContentType $type, array $query, int $limit, int $offset = 0): DrupalResponse
    {
        return $this->fetched($type, $this->client($type)->collection($type->collectionPath, $query + $this->locale->filter($type), $limit, $offset));
    }

    private function client(ContentType $type): CachedDrupal|DrupalClient
    {
        return ($this->drupalFor)($type, $this->locale->prefix($type));
    }

    private function fetched(ContentType $type, DrupalResponse $response): DrupalResponse
    {
        $this->content->fetchedFor($response->document, $this->locale->for($type));

        return $response;
    }
}
