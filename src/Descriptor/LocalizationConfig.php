<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * The languages one level of the descriptor (the site, or one Source) serves, with its default.
 *
 * Built only by DescriptorFactory. A disabled config is inert: it has no languages, every code counts as
 * the default and nothing is prefixed.
 */
final readonly class LocalizationConfig
{
    /**
     * @param  list<string>  $languages  Normalised codes, in the order declared; duplicates are kept for the validator to report.
     * @param  bool  $declared  Whether the descriptor has a block here at all, enabled or not.
     */
    public function __construct(
        public bool $enabled = false,
        public array $languages = [],
        public ?string $defaultLanguage = null,
        public bool $declared = false,
    ) {}

    public function isDefault(string $code): bool
    {
        return ! $this->enabled || $code === $this->defaultLanguage;
    }

    /**
     * The URL (or fetch) prefix of a language: empty for the default, the code otherwise.
     */
    public function prefixFor(string $code): string
    {
        return $this->isDefault($code) ? '' : $code;
    }

    public function has(string $code): bool
    {
        return $this->enabled && in_array($code, $this->languages, true);
    }

    /**
     * @return list<string>
     */
    public function nonDefaultLanguages(): array
    {
        return $this->enabled
            ? array_values(array_filter($this->languages, fn (string $code): bool => ! $this->isDefault($code)))
            : [];
    }
}
