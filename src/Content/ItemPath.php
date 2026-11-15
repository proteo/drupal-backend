<?php

namespace Proteo\DrupalBackend\Content;

use Illuminate\Support\Arr;
use InvalidArgumentException;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\PathCapability;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;

/**
 * The item path of one content type: the alias prefix, the wildcard values and the alias, or for an item
 * without an alias its system path.
 *
 * Every rule about that shape lives here: reading the path from a resource, splitting a stored path into
 * wildcard values and alias, composing one back from them, and the system-path variant that never carries
 * the alias prefix. `split()` and `compose()` are exact inverses.
 *
 * A resource holds its path in the attribute the type declares in `fields.path`: a string alias, or core's
 * `{alias, pid, langcode}` object when no JSON:API Extras enhancer flattens it. An item without an alias gets
 * its system path when the type declares where its internal id lives.
 */
final readonly class ItemPath
{
    private const string SYSTEM_PATTERN = '#^/?(?:node|taxonomy/term)/[1-9][0-9]*$#';

    private function __construct(private ContentType $type) {}

    public static function for(ContentType $type): self
    {
        return new self($type);
    }

    /**
     * Whether a path or URL segment is a system path; the leading slash is optional.
     */
    public static function isSystem(string $path): bool
    {
        return preg_match(self::SYSTEM_PATTERN, $path) === 1;
    }

    /**
     * The item path of a resource: its alias, or its system path when it has none.
     *
     * @param  array<string, mixed>  $resource
     *
     * @throws DrupalBadResponse When the attribute is absent or malformed, the alias does not fit the path structure, or the item has no alias and no usable internal id.
     */
    public function read(array $resource): string
    {
        $alias = $this->alias($resource);

        if ($alias !== null) {
            $this->assertFits($alias, $resource, $this->languageOf($resource));

            return $alias;
        }

        if ($this->type->internalIdSource() === null || $this->type->pathStructure->wildcards() !== []) {
            throw $this->unaliased($resource);
        }

        $id = $this->internalId($resource) ?? throw $this->missing($resource, (string) $this->type->internalIdKey());

        return $this->systemPath($id);
    }

    /**
     * The item's alias as stored, or null when it has none.
     *
     * @param  array<string, mixed>  $resource
     *
     * @throws DrupalBadResponse When the attribute is absent or malformed.
     */
    public function alias(array $resource): ?string
    {
        $attributes = $this->attributes($resource);
        $source = $this->type->pathSource;

        // Absent and present-but-null differ: a mistyped source must never pass for an unaliased item.
        if ($source === null || $source === '' || ! Arr::has($attributes, $source)) {
            throw $this->missing($resource);
        }

        $raw = data_get($attributes, $source);
        $alias = is_array($raw) && array_key_exists('alias', $raw) ? $raw['alias'] : $raw;

        if ($alias !== null && ! is_string($alias)) {
            throw $this->missing($resource);
        }

        return $alias === '' ? null : $alias;
    }

    /**
     * The item's internal id, or null when it is undeclared, absent or not a positive integer.
     *
     * @param  array<string, mixed>  $resource
     */
    public function internalId(array $resource): ?int
    {
        $source = $this->type->internalIdSource();

        if ($source === null) {
            return null;
        }

        $id = data_get($this->attributes($resource), $source);

        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }

        return is_int($id) && $id > 0 ? $id : null;
    }

    /**
     * Splits a stored path into the wildcard values and the alias: strips the alias prefix, takes the first N
     * segments as wildcard values and the rest as the alias.
     *
     * @param  ?string  $language  The language the path is Drupal's alias in; picks a per-language alias prefix.
     * @return array{wildcards: array<string, string>, alias: string}|null Null when the path does not fit the path structure.
     */
    public function split(string $path, ?string $language = null): ?array
    {
        $alias = ltrim($path, '/');
        $names = $this->type->pathStructure->wildcards();
        $prefix = $this->type->aliasPrefixFor($language);

        // A system path never carries the alias prefix.
        if ($prefix !== '' && ! self::isSystem($alias)) {
            if (! str_starts_with($alias, $prefix.'/')) {
                return $names === [] ? ['wildcards' => [], 'alias' => $alias] : null;
            }
            $alias = substr($alias, strlen($prefix) + 1);
        }

        if ($names === []) {
            return ['wildcards' => [], 'alias' => $alias];
        }

        // Wildcard types have no system-path variant.
        $segments = explode('/', $alias);
        if (self::isSystem($alias) || count($segments) <= count($names) || in_array('', $segments, true)) {
            return null;
        }

        $values = array_combine($names, array_slice($segments, 0, count($names)));

        return ['wildcards' => $values, 'alias' => implode('/', array_slice($segments, count($names)))];
    }

    /**
     * Whether a stored path fits the path structure.
     */
    public function fits(string $path, ?string $language = null): bool
    {
        return $this->split($path, $language) !== null;
    }

    /**
     * The item path for a wildcard value per wildcard and an alias: what Drupal resolves. The inverse of `split()`.
     *
     * @param  array<string, string>  $wildcards  Wildcard name to value; every wildcard of the path structure is required.
     * @param  ?string  $language  The language of the alias wanted; picks a per-language alias prefix.
     *
     * @throws InvalidArgumentException When a wildcard value is missing.
     */
    public function compose(array $wildcards, string $alias, ?string $language = null): string
    {
        $segments = [];
        $prefix = $this->type->aliasPrefixFor($language);

        // Drupal's own path is never under the alias prefix; wildcard values sit between the two.
        if ($prefix !== '' && ! self::isSystem($alias)) {
            $segments[] = $prefix;
        }

        foreach ($this->type->pathStructure->wildcards() as $name) {
            $segments[] = $wildcards[$name] ?? throw new InvalidArgumentException("Missing value for wildcard [$name] of content type [{$this->type->key}].");
        }

        $segments[] = ltrim($alias, '/');

        return '/'.implode('/', $segments);
    }

    /**
     * The system path of an entity of the type, by its internal id.
     */
    public function systemPath(int $id): string
    {
        return ($this->type->pathCapability() ?? PathCapability::Node)->systemPath($id);
    }

    /**
     * The `{alias}` route constraint: the configured alias pattern, plus the type's system path, which it
     * never has to admit itself since the package links to system paths on its own.
     */
    public function routePattern(string $aliasPattern): string
    {
        $capability = $this->type->pathCapability();

        return $capability === null ? $aliasPattern : "(?:$aliasPattern)|{$capability->systemPathPattern()}";
    }

    /**
     * The shape of the path for documentation, e.g. `/prefix/<category>/<alias>`.
     *
     * @param  string  $prefix  What to show for the alias prefix; an empty one is left out.
     */
    public function template(string $prefix): string
    {
        $placeholders = array_map(fn (string $name): string => "<$name>", $this->type->pathStructure->wildcards());

        return '/'.implode('/', array_filter([$prefix, ...$placeholders, '<alias>'], fn (string $segment): bool => $segment !== ''));
    }

    /**
     * @param  array<string, mixed>  $resource
     *
     * @throws DrupalBadResponse When the path cannot be split into the type's wildcard values and alias.
     */
    private function assertFits(string $path, array $resource, ?string $language): void
    {
        if ($this->type->pathStructure->wildcards() === [] || $this->fits($path, $language)) {
            return;
        }

        throw new DrupalBadResponse([
            'reason' => 'path does not fit the path structure',
            'content_type' => $this->type->key,
            'resource' => $resource['type'] ?? null,
            'path' => $path,
            'path_structure' => $this->type->pathStructureFor($language)->routeUri(),
            'alias_prefix' => $this->type->aliasPrefixFor($language),
        ]);
    }

    /**
     * The language a resource is served in: its `langcode` for a type with per-language alias prefixes or path structures, else none.
     *
     * @param  array<string, mixed>  $resource
     */
    private function languageOf(array $resource): ?string
    {
        if ($this->type->aliasPrefixes === [] && $this->type->pathStructures === []) {
            return null;
        }

        $langcode = $this->attributes($resource)['langcode'] ?? null;

        return is_string($langcode) && $langcode !== '' ? strtolower($langcode) : $this->type->sourceLanguage;
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    private function attributes(array $resource): array
    {
        return is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [];
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    private function missing(array $resource, string $field = 'path'): DrupalBadResponse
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
    private function unaliased(array $resource): DrupalBadResponse
    {
        $key = $this->type->internalIdKey() ?? 'nid';
        $attribute = 'drupal_internal__'.$key;

        return new DrupalBadResponse([
            'reason' => 'unaliased item',
            'content_type' => $this->type->key,
            'resource' => $resource['type'] ?? null,
            'id' => $resource['id'] ?? null,
            'hint' => "Give the item a path alias in Drupal, or declare fields.$key and expose $attribute to serve it at its system path.",
        ]);
    }
}
