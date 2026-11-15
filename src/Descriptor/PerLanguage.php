<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * A descriptor value that may differ by language: one value for every language, or, on a localized type, a map of
 * language code to value. A language the map leaves out gets the default language's value.
 *
 * Built by DescriptorFactory, which checks only the shape; whether a map fits the type (localized, its languages,
 * an entry for the site default) is reported by DescriptorValidator for every such key alike.
 *
 * @template T
 */
final readonly class PerLanguage
{
    /**
     * @param  T  $default  The site default language's value; for a map without that entry, its first one.
     * @param  array<string, T>  $map  Language code to value as declared; empty for a single value.
     */
    public function __construct(public mixed $default, public array $map = []) {}

    /**
     * The value of a language; null asks for the default language's.
     *
     * @return T
     */
    public function for(?string $language): mixed
    {
        return $language === null ? $this->default : ($this->map[$language] ?? $this->default);
    }

    public function isMap(): bool
    {
        return $this->map !== [];
    }

    /**
     * Every value declared, without repeats: the default and each map entry.
     *
     * @return list<T>
     */
    public function values(): array
    {
        $values = [$this->default];

        foreach ($this->map as $value) {
            if (! in_array($value, $values, false)) {
                $values[] = $value;
            }
        }

        return $values;
    }
}
