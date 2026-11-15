<?php

namespace Proteo\DrupalBackend\Content;

use LogicException;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\DescriptorValidator;

/**
 * The immutable object a view receives for one content item.
 *
 * Fields and resolved relations are read by their frontend names, as
 * properties (`$talk->title`) or through `get()`. An unknown name throws,
 * never renders empty. Every entity also has `id`, `type`, `path` and
 * `url()`. A wildcard segment of the type's path structure resolves to a bound entity, read with `bound()` on the item page only; it may share its name with a field or relation, which keeps the name. A decorator's extras are read with `extra()`. A project may extend this class per content type
 * (named in the descriptor) to add presentation helpers.
 */
readonly class Entity
{
    public string $type;

    /**
     * @param  array<string, mixed>  $values  Field and relation values by frontend name.
     * @param  array<array-key, mixed>  $translations  The `translations` attribute of an item request: language code to `{title, path}` (or the path), with Drupal's own prefix.
     */
    public function __construct(
        protected ContentType $contentType,
        public string $id,
        public ?string $path,
        protected array $values = [],
        private Extras $extras = new Extras,
        private ?string $language = null,
        private ?string $fetchLocale = null,
        private array $translations = [],
    ) {
        $this->type = $contentType->key;

        if ($clash = array_intersect(DescriptorValidator::BUILT_IN_NAMES, array_keys($values))) {
            throw new LogicException('Entity values cannot use the built-in names ['.implode(', ', $clash).'].');
        }
    }

    /**
     * @throws UnknownAttribute
     */
    public function get(string $name): mixed
    {
        if (in_array($name, ['id', 'type', 'path'], true)) {
            return $this->$name;
        }

        if (array_key_exists($name, $this->values)) {
            return $this->values[$name];
        }

        // Declared but absent from the payload, e.g. an optional field left empty.
        if ($this->declares($name)) {
            return null;
        }

        throw UnknownAttribute::named($name, $this->type);
    }

    public function has(string $name): bool
    {
        return $this->declares($name)
            || in_array($name, ['id', 'type', 'path'], true);
    }

    /**
     * The entity a wildcard segment of the path structure resolved to. Only the item page binds it.
     *
     * @throws UnboundWildcard When the name is not a wildcard of this type, or the entity was not loaded through its item page.
     */
    public function bound(string $name): self
    {
        $bound = $this->extras->boundFor($this->type, $this->id);

        if (! $this->isWildcard($name) || $bound === null || ! isset($bound[$name])) {
            throw UnboundWildcard::named($name, $this->type);
        }

        return $bound[$name];
    }

    /**
     * A value the type's decorator added; null when it returned nothing for this entity.
     *
     * @throws LogicException When the type declares no decorator.
     */
    public function extra(string $name): mixed
    {
        $this->assertDecorated();

        return $this->extras->for($this->type, $this->id)[$name] ?? null;
    }

    /**
     * @throws LogicException When the type declares no decorator.
     */
    public function hasExtra(string $name): bool
    {
        $this->assertDecorated();

        return array_key_exists($name, $this->extras->for($this->type, $this->id));
    }

    /**
     * The language this entity is served in: its `langcode`, else the Source's default language.
     */
    public function language(): string
    {
        return $this->language ?? $this->contentType->sourceLanguage;
    }

    /**
     * Whether Drupal served this entity in another language than the one requested, as an untranslated relation is.
     * Never true for a type that is not localized, nor for an entity not fetched for a locale.
     */
    public function isForeign(): bool
    {
        return $this->contentType->localized
            && $this->fetchLocale !== null
            && $this->language() !== $this->fetchLocale;
    }

    /**
     * The public URL: the URL prefix plus the alias without its alias prefix, in the entity's own language.
     */
    public function url(): string
    {
        if ($this->path === null) {
            throw new LogicException("Content type [$this->type] has no path alias, so [$this->id] has no URL.");
        }

        return $this->contentType->url($this->path, $this->language());
    }

    /**
     * The language versions this entity exists in, in the type's language order, itself flagged `current`.
     * Built from the `translations` attribute (item requests only): Drupal's prefix is stripped from each path, the
     * URL rebuilt for its language, and a language the type is not served in is dropped. A language without a
     * translation is absent, never linked. Empty for a type that is not localized or has no path.
     *
     * @return list<Alternate>
     */
    public function alternates(): array
    {
        if (! $this->contentType->localized || $this->path === null) {
            return [];
        }

        $urls = [];
        $self = $this->language();

        foreach ([$self => $this->path] + $this->translationPaths() as $code => $path) {
            try {
                $urls[$code] = $this->contentType->url($path, $code);
            } catch (\InvalidArgumentException) {
                // A language outside the type's, or a path that does not fit its structure.
            }
        }

        $alternates = [];

        foreach ($this->contentType->languages as $code) {
            if (isset($urls[$code])) {
                $alternates[] = Alternate::make($code, $urls[$code], $code === $self);
            }
        }

        return $alternates;
    }

    /**
     * @return array<string, string> Language code to the path without Drupal's language prefix.
     */
    private function translationPaths(): array
    {
        $paths = [];

        foreach ($this->translations as $code => $translation) {
            $code = strtolower((string) $code);
            $path = is_array($translation) ? ($translation['path'] ?? null) : $translation;

            if (is_string($path) && $path !== '') {
                $paths[$code] = $this->withoutPrefix('/'.ltrim($path, '/'), $code);
            }
        }

        return $paths;
    }

    private function withoutPrefix(string $path, string $code): string
    {
        return strtolower($path) === "/$code" ? '/' : (str_starts_with(strtolower($path), "/$code/") ? substr($path, strlen($code) + 1) : $path);
    }

    public function __get(string $name): mixed
    {
        return $this->get($name);
    }

    /**
     * Follows PHP's isset(): a known name holding null is not set, an unknown name is not an error.
     */
    public function __isset(string $name): bool
    {
        return $this->has($name) && $this->get($name) !== null;
    }

    public function __set(string $name, mixed $value): never
    {
        throw new LogicException('Entities are immutable.');
    }

    public function __unset(string $name): never
    {
        throw new LogicException('Entities are immutable.');
    }

    private function assertDecorated(): void
    {
        if ($this->contentType->decorator === null) {
            throw new LogicException("Content type [$this->type] declares no decorator, so it has no extras.");
        }
    }

    private function isWildcard(string $name): bool
    {
        return in_array($name, $this->contentType->pathStructure->wildcards(), true);
    }

    private function declares(string $name): bool
    {
        return isset($this->contentType->fields[$name]) || isset($this->contentType->relations[$name]);
    }
}
