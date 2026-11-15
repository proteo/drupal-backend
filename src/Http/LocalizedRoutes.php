<?php

namespace Proteo\DrupalBackend\Http;

use Closure;
use Illuminate\Routing\Router;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Http\Middleware\SetContentLocale;

/**
 * Registers routes once per language: the package's content, search and suggestion routes, and a site's own
 * behind `Route::drupalLocalized()`.
 *
 * Prefixed groups come first, so `/es` and `/es/...` never reach an unprefixed catch-all; names are
 * `{locale}.{name}`, the default language keeps its plain names and URLs. Every group gets `routes.middleware`
 * then SetContentLocale, and each of its routes the `locale` default SetContentLocale reads.
 */
class LocalizedRoutes
{
    public function __construct(private readonly Router $router, private readonly Descriptor $descriptor) {}

    /**
     * A site's own routes, in every site language.
     *
     * @param  Closure(): void  $routes
     */
    public function register(Closure $routes): void
    {
        $this->group($this->descriptor->localization->nonDefaultLanguages(), fn (?string $locale) => $routes());
    }

    /**
     * Calls `$routes` inside a prefixed group for each of `$languages`, then inside the unprefixed group.
     *
     * @param  list<string>  $languages  The non-default languages that get a prefixed group.
     * @param  Closure(?string): void  $routes  Registers one group's routes; gets its language, null for the unprefixed group.
     * @param  list<string>  $middleware  Added after `routes.middleware` and SetContentLocale.
     * @param  string  $prefix  The URL prefix of every group, after the language's.
     */
    public function group(array $languages, Closure $routes, array $middleware = [], string $prefix = ''): void
    {
        $site = $this->descriptor->localization;

        foreach ([...$languages, null] as $locale) {
            $before = array_map(spl_object_id(...), $this->router->getRoutes()->getRoutes());

            $this->router->group([
                'prefix' => trim($locale.'/'.trim($prefix, '/'), '/'),
                'middleware' => [...$this->descriptor->routes->middleware, SetContentLocale::class, ...$middleware],
                ...($locale === null ? [] : ['as' => $locale.'.']),
            ], fn () => $routes($locale));

            // The unprefixed group carries the site default only when the site is localized, so a site without
            // `localization` registers what it always did.
            $default = $locale ?? ($site->enabled ? $site->defaultLanguage : null);

            if ($default === null) {
                continue;
            }

            // Router groups have no defaults, so the locale is put on each route the group added.
            foreach ($this->router->getRoutes()->getRoutes() as $route) {
                if (! in_array(spl_object_id($route), $before, true)) {
                    $route->defaults('locale', $default);
                }
            }
        }
    }

    /**
     * The name of a route in a language: `{locale}.{name}` for a non-default one, the plain name otherwise.
     */
    public function name(string $name, ?string $locale): string
    {
        return $locale !== null && in_array($locale, $this->descriptor->localization->nonDefaultLanguages(), true) ? $locale.'.'.$name : $name;
    }

    /**
     * A route's name without its `{locale}.` prefix, so the same route can be asked for in another language.
     */
    public function baseName(string $name): string
    {
        foreach ($this->descriptor->localization->nonDefaultLanguages() as $code) {
            if (str_starts_with($name, $code.'.')) {
                return substr($name, strlen($code) + 1);
            }
        }

        return $name;
    }
}
