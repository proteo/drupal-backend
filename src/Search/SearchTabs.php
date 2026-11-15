<?php

namespace Proteo\DrupalBackend\Search;

use Illuminate\Support\Str;
use Proteo\DrupalBackend\Content\ContentLocale;
use Proteo\DrupalBackend\Descriptor\Descriptor;

/**
 * The result groups of the search, in display order: the descriptor's `search.tabs`.
 */
final readonly class SearchTabs
{
    public function __construct(private Descriptor $descriptor) {}

    /**
     * The tabs of the current locale: a localized type only where its Source offers the language.
     *
     * @return list<string> Content type keys.
     */
    public function keys(): array
    {
        return $this->offered($this->descriptor, $this->descriptor->search->tabs);
    }

    /**
     * @param  list<string>  $tabs
     * @return list<string>
     */
    public static function offered(Descriptor $descriptor, array $tabs): array
    {
        $locale = new ContentLocale($descriptor);

        return array_values(array_filter($tabs, fn (string $key): bool => $locale->offers($descriptor->contentType($key))));
    }

    /**
     * The first tab is the default one: unknown values fall back to it.
     */
    public function resolve(string $requested): string
    {
        return in_array($requested, $this->keys(), true) ? $requested : $this->default();
    }

    public function default(): string
    {
        return $this->keys()[0] ?? '';
    }

    public function label(string $key): string
    {
        return __(Str::plural(Str::headline($key)));
    }
}
