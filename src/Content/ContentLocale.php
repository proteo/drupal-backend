<?php

namespace Proteo\DrupalBackend\Content;

use Proteo\DrupalBackend\Client\CollectionRequest;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;

/**
 * The language content of a type is requested in, and what that means for a request: which fetch prefix it goes
 * through and the strict `filter[langcode]` every list of a localized type carries (ADR 0009).
 *
 * The request's locale (or the one fixed with `$fixed`) is read here and clamped to the site languages, else the
 * site default. A type that is not localized has none: it is requested as it always was.
 */
final readonly class ContentLocale
{
    public function __construct(private Descriptor $descriptor, private ?string $fixed = null) {}

    public function for(ContentType $type): ?string
    {
        if (! $type->localized) {
            return null;
        }

        $site = $this->descriptor->localization;
        $locale = strtolower($this->fixed ?? app()->getLocale());

        return $site->has($locale) ? $locale : (string) $site->defaultLanguage;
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
