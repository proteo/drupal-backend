<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * One Drupal backend written to, with the credentials to do it.
 *
 * Writes are never retried, so unlike a Source it carries no retry settings.
 */
final readonly class Destination
{
    /**
     * @param  ?string  $source  The Source whose address this Destination reuses.
     * @param  ?string  $baseUrl  The address, copied from the Source when one is named; null when blank.
     * @param  bool  $declaresBaseUrl  Whether the entry has a `base_url` key of its own, blank or not.
     * @param  array<string, mixed>  $overrides  The HTTP settings (timeout, connect_timeout) this Destination sets itself.
     * @param  list<string>  $languages  The languages its Drupal accepts for writes: declared, else its Source's; empty when the site is not localized.
     * @param  bool  $declaresLanguages  Whether its own `localization` block lists languages (rather than inheriting or opting out).
     */
    public function __construct(
        public string $name,
        public DestinationAuth $auth,
        public ?string $source = null,
        public ?string $baseUrl = null,
        public string $jsonapiPath = '/jsonapi',
        public bool $declaresBaseUrl = false,
        public array $overrides = [],
        public array $languages = [],
        public bool $declaresLanguages = false,
    ) {}

    /** The only HTTP settings a Destination may set. */
    public const array HTTP_KEYS = ['timeout', 'connect_timeout'];

    /**
     * The environment-dependent values that are blank, as descriptor paths relative to the entry.
     * A Destination with any of these cannot be used until they are set.
     *
     * @return list<string>
     */
    public function blankKeys(): array
    {
        return [...($this->baseUrl === null ? ['base_url'] : []), ...$this->auth->blankKeys()];
    }
}
