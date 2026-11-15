<?php

namespace Proteo\DrupalBackend\Http;

use Closure;
use Illuminate\Routing\Router;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Http\Middleware\SetContentLocale;

/**
 * Registers a site's own routes once per site language, behind `Route::drupalLocalized()`.
 *
 * Prefixed groups come first, as for the package's routes; names are `{locale}.{name}`, the default language keeps
 * its plain names and URLs. Every group gets `routes.middleware` then SetContentLocale.
 */
class LocalizedRoutes
{
    public function __construct(private readonly Router $router, private readonly Descriptor $descriptor) {}

    /**
     * @param  Closure(): void  $routes
     */
    public function register(Closure $routes): void
    {
        $site = $this->descriptor->localization;

        foreach ([...$site->nonDefaultLanguages(), null] as $locale) {
            $before = array_map(spl_object_id(...), $this->router->getRoutes()->getRoutes());

            $attributes = [
                'middleware' => [...$this->descriptor->routes->middleware, SetContentLocale::class],
                ...($locale === null ? [] : ['prefix' => $locale, 'as' => $locale.'.']),
            ];

            $this->router->group($attributes, $routes);

            // Router groups have no defaults, so the locale is put on each route the closure added.
            $default = $locale ?? ($site->enabled ? $site->defaultLanguage : null);

            if ($default === null) {
                continue;
            }

            foreach ($this->router->getRoutes()->getRoutes() as $route) {
                if (! in_array(spl_object_id($route), $before, true)) {
                    $route->defaults('locale', $default);
                }
            }
        }
    }
}
