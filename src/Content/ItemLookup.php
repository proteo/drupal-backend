<?php

namespace Proteo\DrupalBackend\Content;

use Closure;
use Proteo\DrupalBackend\Cache\CachedDrupal;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Client\DrupalResponse;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;

/**
 * Fetches one item of a content type by its alias: compose the item path, resolve it, check it points at the
 * type's resource, then read it with the type's includes. The client of each Source is chosen by the caller:
 * the content fetcher passes cached ones, `drupal:validate` uncached ones.
 */
final readonly class ItemLookup
{
    /**
     * @param  Closure(ContentType): (CachedDrupal|DrupalClient)  $drupalFor
     */
    public function __construct(private Closure $drupalFor) {}

    /**
     * @param  array<string, string>  $wildcards  Wildcard name to value; every wildcard of the type's path structure is required.
     * @param  ?string  $language  The language the alias is in; picks a per-language alias prefix.
     *
     * @throws DrupalNotFound When the alias does not resolve to a resource of the type.
     */
    public function byAlias(ContentType $type, string $alias, array $wildcards = [], ?string $language = null): DrupalResponse
    {
        $drupal = ($this->drupalFor)($type);
        $path = $drupal->resolvePath($type->itemPath()->compose($wildcards, $alias, $language))->ensure($type->resourceType(), $type->bundle);

        return $drupal->item($path->resource(), $path->uuid(), $type->includeQuery('item'));
    }
}
