<?php

namespace Proteo\DrupalBackend\Descriptor;

use InvalidArgumentException;

/**
 * The validated description of a project's Drupal content model.
 */
final readonly class Descriptor
{
    public const int SCHEMA_VERSION = 2;

    /**
     * @param  array<string, Source>  $sources
     * @param  array<string, ContentType>  $contentTypes
     * @param  array<string, Destination>  $destinations
     */
    public function __construct(
        public array $sources,
        public string $defaultSource,
        public array $contentTypes,
        public SearchConfig $search = new SearchConfig,
        public RoutesConfig $routes = new RoutesConfig,
        public WebhookConfig $webhook = new WebhookConfig,
        public LimitsConfig $limits = new LimitsConfig,
        public HttpConfig $http = new HttpConfig,
        public CacheConfig $cache = new CacheConfig,
        public RelatedConfig $related = new RelatedConfig,
        public array $destinations = [],
        public LocalizationConfig $localization = new LocalizationConfig,
        public int $schemaVersion = self::SCHEMA_VERSION,
    ) {}

    public function contentType(string $key): ContentType
    {
        return $this->contentTypes[$key] ?? throw new InvalidArgumentException("Unknown content type [$key].");
    }

    public function source(string $name): Source
    {
        return $this->sources[$name] ?? throw new InvalidArgumentException("Unknown source [$name].");
    }

    public function destination(string $name): Destination
    {
        return $this->destinations[$name] ?? throw new InvalidArgumentException("Unknown destination [$name].");
    }

    /**
     * The content types that have a search tab, in descriptor order.
     *
     * @return array<string, ContentType>
     */
    public function searchableTypes(): array
    {
        return array_filter($this->contentTypes, fn (ContentType $type): bool => $type->searchable);
    }

    /**
     * Whether the type has a search tab and suggestions: search is on and the type is searchable.
     */
    public function isSearchable(ContentType $type): bool
    {
        return $this->search->enabled && $type->searchable;
    }

    /**
     * The languages a localized type is served in: its Source's. Empty for a type that is not localized.
     *
     * @return list<string>
     */
    public function languagesFor(ContentType $type): array
    {
        return $type->localized ? $this->source($type->source)->localization->languages : [];
    }

    /**
     * @return array<string, ContentType>
     */
    public function ofRole(Role $role): array
    {
        return array_filter($this->contentTypes, fn (ContentType $type): bool => $type->role === $role);
    }
}
