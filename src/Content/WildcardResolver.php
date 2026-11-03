<?php

namespace Proteo\DrupalBackend\Content;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Proteo\DrupalBackend\Cache\CachedDrupal;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Client\JsonApiDocument;
use Proteo\DrupalBackend\Client\PathResolver;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;

/**
 * Turns the wildcard values of an item's path into the entities they name.
 *
 * Each value is first looked for among the main document's included resources (matched by title slug, since a
 * wildcard value is the slug of the bound entity's title), then fetched by its alias. Bound resources are plain
 * entities: they are never bound themselves.
 */
class WildcardResolver
{
    /**
     * @param  Closure(ContentType): (CachedDrupal|DrupalClient)  $drupalFor  The client of a content type's Source; the validator passes uncached ones.
     */
    public function __construct(
        private readonly Descriptor $descriptor,
        private readonly ContentMapper $content,
        private readonly Closure $drupalFor,
    ) {}

    /**
     * @param  array<string, string>  $wildcards  Wildcard name to value.
     * @param  JsonApiDocument  $document  The main item's document, scanned for included resources.
     * @return array<string, Entity> By wildcard name, in the path structure's order.
     *
     * @throws DrupalNotFound When a wildcard cannot be resolved to an entity of its type.
     */
    public function resolve(ContentType $type, array $wildcards, JsonApiDocument $document): array
    {
        $bound = [];

        foreach ($type->pathStructure->wildcards() as $name) {
            $value = $wildcards[$name] ?? throw new InvalidArgumentException("Missing value for wildcard [$name] of content type [$type->key].");

            $bound[$name] = $this->resolveOne($type, $name, $value, $document)['entity'];
        }

        return $bound;
    }

    /**
     * Resolves a single wildcard.
     *
     * @return array{entity: Entity, via: 'included'|'fetched'}
     *
     * @throws DrupalNotFound When the value cannot be resolved to an entity of the bound type.
     */
    public function resolveOne(ContentType $type, string $name, string $value, JsonApiDocument $document): array
    {
        try {
            $included = $this->included($name, $value, $document);

            return $included !== null
                ? ['entity' => $included, 'via' => 'included']
                : ['entity' => $this->fetch($name, $value), 'via' => 'fetched'];
        } catch (DrupalNotFound|DrupalBadResponse $e) {
            Log::warning('Wildcard could not be resolved.', ['type' => $type->key, 'wildcard' => $name, 'value' => $value, 'exception' => $e::class]);

            throw new DrupalNotFound(['wildcard' => $name, 'value' => $value, 'cause' => $e::class], $e);
        }
    }

    /**
     * The one included resource of the bound type whose title slugs to the value; none when there is no match or it is ambiguous.
     */
    private function included(string $name, string $value, JsonApiDocument $document): ?Entity
    {
        $target = $this->descriptor->contentType($name);
        $title = $target->titleAttribute();

        if ($title === null) {
            return null;
        }

        $matches = array_filter(
            $document->includedOfType($target->resourceType()),
            fn (array $resource): bool => is_string($text = data_get($resource['attributes'] ?? [], $title))
                && Str::slug(html_entity_decode($text)) === $value,
        );

        return count($matches) === 1 ? $this->content->map($name, reset($matches), $document) : null;
    }

    private function fetch(string $name, string $value): Entity
    {
        $target = $this->descriptor->contentType($name);
        $drupal = ($this->drupalFor)($target);
        $alias = '/'.($target->aliasPrefix === '' ? '' : $target->aliasPrefix.'/').$value;

        $path = (new PathResolver($drupal))->resolve($alias, $target->resourceType(), $target->bundle);
        $response = $drupal->item($path->resource(), $path->uuid(), ($include = $target->include('item')) === '' ? [] : ['include' => $include]);

        $entity = $this->content->map($name, $response->data(), $response->document);
        $this->content->decorate($response->document);

        return $entity;
    }
}
