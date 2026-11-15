<?php

namespace Proteo\DrupalBackend\Content;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Proteo\DrupalBackend\Client\JsonApiDocument;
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
     * @param  ItemLookup  $lookup  Fetches a bound entity by alias; the validator passes one with uncached clients.
     */
    public function __construct(
        private readonly Descriptor $descriptor,
        private readonly ContentMapper $content,
        private readonly ItemLookup $lookup,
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
                : ['entity' => $this->fetch($name, $value, $document), 'via' => 'fetched'];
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

    private function fetch(string $name, string $value, JsonApiDocument $parent): Entity
    {
        $target = $this->descriptor->contentType($name);
        $response = $this->lookup->byAlias($target, $value);
        // A bound entity is fetched for the locale of the item it belongs to.
        $this->content->fetchedFor($response->document, $this->content->localeOf($parent));

        return $this->content->entity($name, $response->data(), $response->document);
    }
}
