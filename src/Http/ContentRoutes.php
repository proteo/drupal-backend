<?php

namespace Proteo\DrupalBackend\Http;

use Illuminate\Routing\Router;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\PathStructure;
use Proteo\DrupalBackend\Descriptor\Role;
use Proteo\DrupalBackend\Http\Controllers\ContentItemController;
use Proteo\DrupalBackend\Http\Controllers\ContentListingController;
use Proteo\DrupalBackend\Http\Controllers\ContentPageController;

/**
 * Registers the item and listing routes the descriptor implies:
 * `path_structure` named `{key}`, `listing.path` named `{key}.index`, and
 * each Page's `routes` entry (slug => URL) named `page.{slug}`.
 *
 * Pages and listings are registered before item routes, items most specific first and a catch-all
 * `/{alias}` after every other one, so none of them is shadowed.
 */
class ContentRoutes
{
    public function __construct(
        private readonly Router $router,
        private readonly Descriptor $descriptor,
        private readonly LocalizedRoutes $localized,
    ) {}

    /**
     * @param  list<string>|null  $only  Content type keys to register; null for all that have routes.
     */
    public function register(?array $only = null): void
    {
        $types = array_filter(
            $this->descriptor->contentTypes,
            fn (ContentType $type): bool => $type->served
                && ($only === null || in_array($type->key, $only, true)),
        );
        $pages = array_filter(
            $this->descriptor->contentTypes,
            fn (ContentType $type): bool => $type->role === Role::Page && $type->routes !== []
                && ($only === null || in_array($type->key, $only, true)),
        );

        if ($types === [] && $pages === []) {
            return;
        }

        $this->localized->group($this->descriptor->localization->nonDefaultLanguages(), function (?string $locale) use ($types, $pages): void {
            // A language's group holds only the types localized in it.
            $inLocale = fn (ContentType $type): bool => $locale === null || ($type->localized && in_array($locale, $type->languages, true));

            $this->routes($locale, array_filter($types, $inLocale), array_filter($pages, $inLocale));
        }, ['throttle:content'], $this->descriptor->routes->prefix);
    }

    /**
     * One group's routes: the unprefixed default ($locale null) or one non-default language.
     *
     * @param  array<array-key, ContentType>  $types
     * @param  array<array-key, ContentType>  $pages
     */
    private function routes(?string $locale, array $types, array $pages): void
    {
        $routes = $this->descriptor->routes;
        $excluded = $locale === null ? $this->descriptor->localization->nonDefaultLanguages() : [];

        foreach ($pages as $type) {
            foreach ($type->routes as $slug => $url) {
                $this->router->get($url->for($locale), ContentPageController::class)
                    ->defaults('contentType', $type->key)
                    ->defaults('slug', (string) $slug)
                    ->name('page.'.$slug);
            }
        }

        foreach ($types as $type) {
            if ($type->hasListing()) {
                $this->router->get($type->listingPath, ContentListingController::class)
                    ->defaults('contentType', $type->key)
                    ->name($type->key.'.index');
            }
        }

        // Laravel takes the first route that matches, so fixed paths come before patterns, items with more
        // literals before those with parameters, and a catch-all `{alias}` structure (which matches anything)
        // comes last, whatever order the descriptor uses.
        uasort($types, fn (ContentType $a, ContentType $b): int => $a->pathStructure->for($locale)->specificity() <=> $b->pathStructure->for($locale)->specificity());

        foreach ($types as $type) {
            $structure = $type->pathStructure->for($locale);
            $route = $this->router->get($structure->routeUri(), ContentItemController::class)
                ->defaults('contentType', $type->key)
                // Wildcard types have no system-path variant: no redirect, and an item without alias is a bad response.
                ->where('alias', $this->exclude($structure->wildcards() === [] ? $type->itemPath()->routePattern($routes->aliasPattern) : $routes->aliasPattern, $structure->isCatchAll() ? $excluded : []))
                ->name($type->key);

            // A leading wildcard would take `/es/...` too, which must stay a 404 for a type that is not localized.
            $first = $structure->segments[0];
            if ($excluded !== [] && $first !== PathStructure::ALIAS && str_starts_with($first, '{')) {
                $route->where(trim($first, '{}'), $this->exclude('[^/]+', $excluded));
            }
        }
    }

    /**
     * Rejects a value that is, as a whole segment, one of the codes; the lookahead stops at `/` or the end.
     *
     * @param  list<string>  $codes
     */
    private function exclude(string $pattern, array $codes): string
    {
        if ($codes === []) {
            return $pattern;
        }

        return '(?!(?:'.implode('|', array_map(fn (string $code): string => preg_quote($code, '/'), $codes)).')(?![^/]))(?:'.$pattern.')';
    }
}
