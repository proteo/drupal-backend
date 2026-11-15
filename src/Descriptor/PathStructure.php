<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * How this site serves a content type: `/`-separated segments ending in `{alias}`.
 *
 * A plain segment is a literal of the public URL; a `{name}` segment other than `{alias}` is a wildcard segment.
 */
final readonly class PathStructure
{
    public const string ALIAS = '{alias}';

    private const string PLACEHOLDER = '/^\{([A-Za-z_][A-Za-z0-9_]*)\}$/';

    /**
     * @param  list<string>  $segments  As written, e.g. `['book', '{alias}']`.
     */
    private function __construct(public array $segments) {}

    /**
     * @param  string  $at  Where the value was declared, for messages.
     *
     * @throws InvalidDescriptor
     */
    public static function parse(mixed $value, string $at): self
    {
        if (! is_string($value)) {
            throw InvalidDescriptor::because($at, 'a string is required, e.g. \'book/{alias}\'');
        }

        $path = trim($value, '/');

        if ($path === '') {
            throw InvalidDescriptor::because($at, 'must not be empty; an empty prefix is now written `{alias}`');
        }

        $segments = explode('/', $path);

        foreach ($segments as $segment) {
            if ($segment === '') {
                throw InvalidDescriptor::because($at, "[$path] has an empty segment; remove the doubled `/`");
            }

            if (preg_match('/[{}]/', $segment) === 1 && preg_match(self::PLACEHOLDER, $segment) !== 1) {
                throw InvalidDescriptor::because($at, "segment [$segment] must be a plain literal or exactly `{name}`");
            }
        }

        $aliases = array_keys($segments, self::ALIAS, true);

        if ($aliases !== [count($segments) - 1]) {
            throw InvalidDescriptor::because($at, "[$path] must contain `{alias}` exactly once, as its last segment");
        }

        return new self($segments);
    }

    /**
     * The structure used when a content type declares none: its key as a literal.
     */
    public static function default(string $key): self
    {
        return new self([$key, self::ALIAS]);
    }

    /**
     * Names of the wildcard segments, in order.
     *
     * @return list<string>
     */
    public function wildcards(): array
    {
        $names = [];

        foreach ($this->segments as $segment) {
            if ($segment !== self::ALIAS && preg_match(self::PLACEHOLDER, $segment, $match) === 1) {
                $names[] = $match[1];
            }
        }

        return $names;
    }

    /**
     * Whether `{alias}` is the only segment, so the route matches any single segment.
     */
    public function isCatchAll(): bool
    {
        return $this->segments === [self::ALIAS];
    }

    /**
     * Which positions are literals (with their text) and which are placeholders; two structures with the same
     * shape match the same URLs.
     */
    public function shape(): string
    {
        return implode('/', array_map(
            fn (string $segment): string => preg_match(self::PLACEHOLDER, $segment) === 1 ? '{}' : $segment,
            $this->segments,
        ));
    }

    /**
     * The placeholder at each position, null for a literal; structures that differ in literal text only have the same.
     *
     * @return list<?string>
     */
    public function placeholders(): array
    {
        return array_map(fn (string $segment): ?string => preg_match(self::PLACEHOLDER, $segment) === 1 ? $segment : null, $this->segments);
    }

    /**
     * Sorts a more specific structure first: a literal ranks before a placeholder, position by position, and
     * a catch-all comes after everything else.
     */
    public function specificity(): string
    {
        return ($this->isCatchAll() ? '1' : '0').implode('', array_map(
            fn (string $segment): string => preg_match(self::PLACEHOLDER, $segment) === 1 ? '1' : '0',
            $this->segments,
        ));
    }

    /**
     * The route URI, as written.
     */
    public function routeUri(): string
    {
        return implode('/', $this->segments);
    }

    /**
     * The public path with every placeholder filled; literals stay as written.
     *
     * @param  array<string, string>  $values  Wildcard names, and `alias`, to their value.
     */
    public function fill(array $values): string
    {
        return implode('/', array_map(
            fn (string $segment): string => preg_match(self::PLACEHOLDER, $segment, $match) === 1 ? ($values[$match[1]] ?? '') : $segment,
            $this->segments,
        ));
    }
}
