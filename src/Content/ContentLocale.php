<?php

namespace Proteo\DrupalBackend\Content;

use Proteo\DrupalBackend\Client\CollectionRequest;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;

/**
 * The language content of a type is requested in, and what that means for a request: which fetch prefix it goes
 * through and the strict `filter[langcode]` every list of a localized type carries (ADR 0009); and the language
 * Drupal actually served a resource in.
 *
 * The active locale (or the one fixed with `$fixed`) is read here, and only here for content, and clamped to the site
 * languages, else the site default. A type that is not localized has none: it is requested as it always was.
 */
final readonly class ContentLocale
{
    public function __construct(private Descriptor $descriptor, private ?string $fixed = null) {}

    /**
     * The active locale clamped to the site languages, else the site default; null when the site is not localized.
     */
    public function active(): ?string
    {
        $site = $this->descriptor->localization;

        if (! $site->enabled) {
            return null;
        }

        $locale = strtolower($this->fixed ?? app()->getLocale());

        return $site->has($locale) ? $locale : (string) $site->defaultLanguage;
    }

    public function for(ContentType $type): ?string
    {
        return $type->localized ? $this->active() : null;
    }

    /**
     * The language Drupal served a resource in, as its `langcode` names it; null when it carries none.
     *
     * @param  array<string, mixed>  $resource
     */
    public static function served(array $resource): ?string
    {
        $langcode = is_array($resource['attributes'] ?? null) ? ($resource['attributes']['langcode'] ?? null) : null;

        return is_string($langcode) && $langcode !== '' ? strtolower($langcode) : null;
    }

    /**
     * The language a resource of a localized type is in: the one it was served in, else its Source's default
     * (a resource without `langcode`); null for a type that is not localized.
     *
     * @param  array<string, mixed>  $resource
     */
    public static function languageOf(ContentType $type, array $resource): ?string
    {
        return $type->localized ? (self::served($resource) ?? $type->sourceLanguage) : null;
    }

    /**
     * Whether the type has content in the current locale: a type that is not localized always does, a localized one
     * only in the languages its Source offers.
     */
    public function offers(ContentType $type): bool
    {
        $locale = $this->for($type);

        return $locale === null || in_array($locale, $type->languages, true);
    }

    /**
     * The fetch prefix of the type's requests: empty for a type that is not localized and for its Source's default language.
     */
    public function prefix(ContentType $type): string
    {
        $locale = $this->for($type);

        return $locale === null ? '' : $this->descriptor->source($type->source)->localization->prefixFor($locale);
    }

    /**
     * The condition that hides foreign entities from a list of the type.
     *
     * @return array<string, string>
     */
    public function filter(ContentType $type): array
    {
        $locale = $this->for($type);

        return $locale === null ? [] : ['filter[langcode]' => $locale];
    }

    public function restrict(ContentType $type, CollectionRequest $request): CollectionRequest
    {
        $filter = $this->filter($type);

        return $filter === [] ? $request : new CollectionRequest($request->resource, $request->query + $filter, $request->limit, $request->offset);
    }
}
