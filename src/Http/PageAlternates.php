<?php

namespace Proteo\DrupalBackend\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Proteo\DrupalBackend\Content\Alternate;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;

/**
 * The language versions of the page being served, for the `alternates()` helper.
 *
 * Package controllers hand it the list they computed (an item's from its translations, a listing's or the search
 * page's from the route in each language of the type); a site-owned route has none, so the current route is
 * offered in every site language. Registered per request.
 */
class PageAlternates
{
    /** @var list<Alternate>|null */
    private ?array $alternates = null;

    public function __construct(private readonly Descriptor $descriptor, private readonly Request $request) {}

    /**
     * @param  list<Alternate>  $alternates
     */
    public function set(array $alternates): void
    {
        $this->alternates = $alternates;
    }

    /**
     * @return list<Alternate>
     */
    public function current(): array
    {
        return $this->alternates ??= $this->forRoute();
    }

    /**
     * The current route in each language: those of the type when one applies (none when it is not localized), else
     * every language a localized type is served in (the search page), else every site language.
     *
     * @return list<Alternate>
     */
    public function forRoute(?ContentType $type = null, bool $typed = false): array
    {
        $route = $this->request->route();
        $site = $this->descriptor->localization;

        if (! $route instanceof Route || ! $site->enabled || ($typed && ! ($type?->localized ?? false))) {
            return [];
        }

        $name = $this->baseName((string) $route->getName());

        if ($name === '') {
            return [];
        }

        $parameters = array_intersect_key($route->parameters(), array_flip($route->parameterNames()));
        $query = array_diff_key($this->request->query(), ['page' => true]);
        $active = $site->has($locale = strtolower(app()->getLocale())) ? $locale : (string) $site->defaultLanguage;

        $alternates = [];

        foreach ($this->languages($type, $site->languages) as $code) {
            $url = localized_route($name, $parameters, $code);
            $alternates[] = Alternate::make($code, $url, $code === $active, $query === [] ? $url : $url.'?'.http_build_query($query));
        }

        return $alternates;
    }

    /**
     * @param  list<string>  $siteLanguages
     * @return list<string>
     */
    private function languages(?ContentType $type, array $siteLanguages): array
    {
        if ($type !== null) {
            return $type->languages;
        }

        $served = [];
        foreach ($this->descriptor->contentTypes as $other) {
            $served = [...$served, ...$other->languages];
        }

        // The search page and site routes: the languages a localized type is served in, else all of the site's.
        return $served === [] ? $siteLanguages : array_values(array_intersect($siteLanguages, $served));
    }

    /**
     * The route's name without its `{locale}.` prefix, so the same route can be asked for in another language.
     */
    private function baseName(string $name): string
    {
        foreach ($this->descriptor->localization->nonDefaultLanguages() as $code) {
            if (str_starts_with($name, $code.'.')) {
                return substr($name, strlen($code) + 1);
            }
        }

        return $name;
    }
}
