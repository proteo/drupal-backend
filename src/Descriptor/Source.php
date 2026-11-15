<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * One Drupal backend connection.
 */
final readonly class Source
{
    /**
     * @param  list<string>  $flushAlsoSources  Sources whose cache a webhook for this one also flushes.
     * @param  array<string, mixed>  $overrides  The HTTP settings (see HttpConfig::KEYS) this Source sets itself; the others are the shared ones.
     * @param  LocalizationConfig  $localization  The languages this Source's Drupal serves: the site's unless declared, disabled when monolingual or when the site is not localized.
     */
    public function __construct(
        public string $name,
        public string $baseUrl,
        public string $jsonapiPath = '/jsonapi',
        public string $filesPath = '',
        public ?string $frontendUrl = null,
        public ?string $webhookSecret = null,
        public ?int $webhookTolerance = null,
        public array $flushAlsoSources = [],
        public array $overrides = [],
        public LocalizationConfig $localization = new LocalizationConfig,
    ) {}
}
