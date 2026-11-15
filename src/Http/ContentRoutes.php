<?php

namespace Proteo\DrupalBackend\Http;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\PathStructure;
use Proteo\DrupalBackend\Descriptor\Role;
use Proteo\DrupalBackend\Http\Controllers\ContentItemController;
use Proteo\DrupalBackend\Http\Controllers\ContentListingController;
use Proteo\DrupalBackend\Http\Controllers\ContentPageController;
use Proteo\DrupalBackend\Http\Middleware\SetContentLocale;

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
    public function __construct(private readonly Router $router, private readonly Descriptor $descriptor) {}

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

        // Prefixed groups first: a non-default language code is never a valid unprefixed first segment,
        // but registering them earlier keeps `/es` and `/es/...` from ever reaching a catch-all.
        foreach ($this->descriptor->localization->nonDefaultLanguages() as $locale) {
            $inLocale = fn (ContentType $type): bool => $type->localized && in_array($locale, $type->languages, true);

            $this->group($locale, array_filter($types, $inLocale), array_filter($pages, $inLocale));
        }

        $this->group(null, $types, $pages);
    }

    /**
     * One set of routes: the unprefixed default ($locale null) or one non-default language.
     *
     * @param  array<array-key, ContentType>  $types
     * @param  array<array-key, ContentType>  $pages
     */
    private function group(?string $locale, array $types, array $pages): void
    {
        if ($types === [] && $pages === []) {
            return;
        }

        $routes = $this->descriptor->routes;
        $site = $this->descriptor->localization;
        $names = $locale === null ? '' : $locale.'.';
        $excluded = $locale === null ? $site->nonDefaultLanguages() : [];

        // Laravel takes the first route that matches, so fixed paths come before patterns, items with more
        // literals before those with parameters, and a catch-all `{alias}` structure (which matches anything)
        // comes last, whatever order the descriptor uses.
        $items = $types;
        uasort($items, fn (ContentType $a, ContentType $b): int => $a->pathStructureFor($locale)->specificity() <=> $b->pathStructureFor($locale)->specificity());

        // The locale is a route default, so SetContentLocale needs no URL parsing. The default set carries the
        // site default only when the site is localized, so a site without `localization` registers what it always did.
        $localeDefault = $locale ?? ($site->enabled ? $site->defaultLanguage : null);

        $this->router
            ->prefix(trim($locale.'/'.trim($routes->prefix, '/'), '/'))
            ->middleware([...$routes->middleware, SetContentLocale::class, 'throttle:content'])
            ->group(function () use ($types, $items, $pages, $routes, $locale, $names, $excluded, $localeDefault): void {
                foreach ($pages as $type) {
                    foreach ($type->routes as $slug => $url) {
                        // A per-locale map resolves per locale; a plain string is the same URL in every locale.
                        $this->localeDefault($this->router->get($locale === null ? $url : ($type->localizedRoutes[$slug][$locale] ?? $url), ContentPageController::class), $localeDefault)
                            ->defaults('contentType', $type->key)
                            ->defaults('slug', (string) $slug)
                            ->name($names.'page.'.$slug);
                    }
                }

                foreach ($types as $type) {
                    if ($type->hasListing()) {
                        $this->localeDefault($this->router->get($type->listingPath, ContentListingController::class), $localeDefault)
                            ->defaults('contentType', $type->key)
                            ->name($names.$type->key.'.index');
                    }
                }

                foreach ($items as $type) {
                    $structure = $type->pathStructureFor($locale);
                    $route = $this->localeDefault($this->router->get($structure->routeUri(), ContentItemController::class), $localeDefault)
                        ->defaults('contentType', $type->key)
                        // Wildcard types have no system-path variant: no redirect, and an item without alias is a bad response.
                        ->where('alias', $this->exclude($structure->wildcards() === [] ? $type->itemPath()->routePattern($routes->aliasPattern) : $routes->aliasPattern, $structure->isCatchAll() ? $excluded : []))
                        ->name($names.$type->key);

                    // A leading wildcard would take `/es/...` too, which must stay a 404 for a type that is not localized.
                    $first = $structure->segments[0];
                    if ($excluded !== [] && $first !== PathStructure::ALIAS && str_starts_with($first, '{')) {
                        $route->where(trim($first, '{}'), $this->exclude('[^/]+', $excluded));
                    }
                }
            });
    }

    private function localeDefault(Route $route, ?string $locale): Route
    {
        return $locale === null ? $route : $route->defaults('locale', $locale);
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
