<?php

namespace Proteo\DrupalBackend\Content;

use Illuminate\Support\Arr;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;

/**
 * Reads an item's path from the attribute its content type declares in `fields.path`.
 *
 * The attribute holds a string alias, or core's `{alias, pid, langcode}` object
 * when no JSON:API Extras enhancer flattens it. An item without an alias gets
 * its system path when the type declares where its internal id lives.
 */
final class ItemPath
{
    /**
     * @param  array<string, mixed>  $resource
     *
     * @throws DrupalBadResponse When the attribute is absent or malformed, or the item has no alias and no usable internal id.
     */
    public static function resolve(ContentType $type, array $resource): string
    {
        $alias = self::alias($type, $resource);

        if ($alias !== null) {
            self::assertFits($type, $alias, $resource);

            return $alias;
        }

        if ($type->internalIdSource() === null || $type->pathStructure->wildcards() !== []) {
            throw self::unaliased($type, $resource);
        }

        $id = self::internalId($type, $resource) ?? throw self::missing($resource, (string) $type->internalIdKey());

        return SystemPath::of($type, $id);
    }

    /**
     * @param  array<string, mixed>  $resource
     *
     * @throws DrupalBadResponse When the path cannot be split into the type's wildcard values and alias.
     */
    private static function assertFits(ContentType $type, string $path, array $resource): void
    {
        if ($type->pathStructure->wildcards() === [] || $type->splitPath($path) !== null) {
            return;
        }

        throw new DrupalBadResponse([
            'reason' => 'path does not fit the path structure',
            'content_type' => $type->key,
            'resource' => $resource['type'] ?? null,
            'path' => $path,
            'path_structure' => $type->pathStructure->routeUri(),
            'alias_prefix' => $type->aliasPrefix,
        ]);
    }

    /**
     * The item's alias, or null when it has none.
     *
     * @param  array<string, mixed>  $resource
     *
     * @throws DrupalBadResponse When the attribute is absent or malformed.
     */
    public static function alias(ContentType $type, array $resource): ?string
    {
        $attributes = self::attributes($resource);
        $source = $type->pathSource;

        // Absent and present-but-null differ: a mistyped source must never pass for an unaliased item.
        if ($source === null || $source === '' || ! Arr::has($attributes, $source)) {
            throw self::missing($resource);
        }

        $raw = data_get($attributes, $source);
        $alias = is_array($raw) && array_key_exists('alias', $raw) ? $raw['alias'] : $raw;

        if ($alias !== null && ! is_string($alias)) {
            throw self::missing($resource);
        }

        return $alias === '' ? null : $alias;
    }

    /**
     * The item's internal id, or null when it is undeclared, absent or not a positive integer.
     *
     * @param  array<string, mixed>  $resource
     */
    public static function internalId(ContentType $type, array $resource): ?int
    {
        $source = $type->internalIdSource();

        if ($source === null) {
            return null;
        }

        $id = data_get(self::attributes($resource), $source);

        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }

        return is_int($id) && $id > 0 ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    private static function attributes(array $resource): array
    {
        return is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [];
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    private static function missing(array $resource, string $field = 'path'): DrupalBadResponse
    {
        return new DrupalBadResponse([
            'reason' => 'missing required field',
            'field' => $field,
            'resource' => $resource['type'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    private static function unaliased(ContentType $type, array $resource): DrupalBadResponse
    {
        $key = $type->internalIdKey() ?? 'nid';
        $attribute = 'drupal_internal__'.$key;

        return new DrupalBadResponse([
            'reason' => 'unaliased item',
            'content_type' => $type->key,
            'resource' => $resource['type'] ?? null,
            'id' => $resource['id'] ?? null,
            'hint' => "Give the item a path alias in Drupal, or declare fields.$key and expose $attribute to serve it at its system path.",
        ]);
    }
}
