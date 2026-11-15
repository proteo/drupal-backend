<?php

namespace Proteo\DrupalBackend\Http;

use Closure;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Http\Controllers\DrupalWebhookController;
use Proteo\DrupalBackend\Http\Controllers\SearchPageController;
use Proteo\DrupalBackend\Http\Controllers\SearchSuggestionsController;
use Proteo\DrupalBackend\Http\Middleware\SetContentLocale;
use Proteo\DrupalBackend\Http\Middleware\VerifyDrupalWebhook;

/**
 * Routes every project with a descriptor gets: the webhook for each Source
 * and, when search is enabled, the search page and the suggestions endpoint.
 */
class InfrastructureRoutes
{
    public function __construct(private readonly Router $router, private readonly Descriptor $descriptor) {}

    public function register(): void
    {
        $this->webhook();

        if ($this->descriptor->search->enabled) {
            $this->searchPage();
            $this->suggestions();
        }
    }

    /**
     * No web group: the webhook is authenticated by its signature, so it has
     * no session and no CSRF token. A Source without a secret answers 404.
     */
    private function webhook(): void
    {
        $path = $this->descriptor->webhook->path;
        $middleware = ['throttle:cache-flush-webhook', VerifyDrupalWebhook::class];

        $this->router->post($path, DrupalWebhookController::class)
            ->defaults('source', $this->descriptor->defaultSource)
            ->middleware($middleware)
            ->name('hooks.drupal');

        $this->router->post($path.'/{source}', DrupalWebhookController::class)
            ->where('source', '[A-Za-z0-9_-]+')
            ->middleware($middleware)
            ->name('hooks.drupal.source');
    }

    private function searchPage(): void
    {
        $this->localized('throttle:content', function (string $names): Route {
            return $this->router->get('search', SearchPageController::class)->name($names.'search');
        });
    }

    private function suggestions(): void
    {
        $this->localized('throttle:search-suggest', function (string $names): Route {
            return $this->router->get('search/suggest', SearchSuggestionsController::class)->name($names.'search.suggest');
        });
    }

    /**
     * Registers the routes once per non-default language that any localized type is served in (those groups
     * first), then unprefixed; the callback gets the name prefix (`es.` or empty).
     *
     * @param  Closure(string): Route  $routes
     */
    private function localized(string $throttle, Closure $routes): void
    {
        $site = $this->descriptor->localization;
        $served = [];

        foreach ($this->descriptor->contentTypes as $type) {
            $served = [...$served, ...$type->languages];
        }

        foreach ([...$site->nonDefaultLanguages(), null] as $locale) {
            if ($locale !== null && ! in_array($locale, $served, true)) {
                continue;
            }

            $default = $locale ?? ($site->enabled ? $site->defaultLanguage : null);
            $prefix = trim($locale.'/'.trim($this->descriptor->routes->prefix, '/'), '/');

            $this->router->prefix($prefix)
                ->middleware([...$this->descriptor->routes->middleware, SetContentLocale::class, $throttle])
                ->group(function () use ($routes, $locale, $default): void {
                    $route = $routes($locale === null ? '' : $locale.'.');

                    if ($default !== null) {
                        $route->defaults('locale', $default);
                    }
                });
        }
    }
}
