<?php

namespace Proteo\DrupalBackend\Http;

use Illuminate\Routing\Router;
use Proteo\DrupalBackend\Content\SystemPath;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\Role;
use Proteo\DrupalBackend\Http\Controllers\ContentItemController;
use Proteo\DrupalBackend\Http\Controllers\ContentListingController;
use Proteo\DrupalBackend\Http\Controllers\ContentPageController;

/**
 * Registers the item and listing routes the descriptor implies:
 * `/{url_prefix}/{alias}` named `{key}`, `listing.path` named `{key}.index`, and
 * each Page's `routes` entry (slug => URL) named `page.{slug}`.
 *
 * Pages and listings are registered before item routes, and a catch-all
 * `/{alias}` after every prefixed one, so none of them is shadowed.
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

        $routes = $this->descriptor->routes;

        // Laravel takes the first route that matches, so fixed paths come before patterns, and an empty
        // `url_prefix` (whose `{alias}` matches anything) comes last, whatever order the descriptor uses.
        $items = $types;
        uasort($items, fn (ContentType $a, ContentType $b): int => ($a->urlPrefix === '') <=> ($b->urlPrefix === ''));

        $this->router->prefix($routes->prefix)->middleware([...$routes->middleware, 'throttle:content'])->group(function () use ($types, $items, $pages, $routes): void {
            foreach ($pages as $type) {
                foreach ($type->routes as $slug => $url) {
                    $this->router->get($url, ContentPageController::class)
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

            foreach ($items as $type) {
                $this->router->get(trim($type->urlPrefix.'/{alias}', '/'), ContentItemController::class)
                    ->defaults('contentType', $type->key)
                    ->where('alias', SystemPath::routePattern($type, $routes->aliasPattern))
                    ->name($type->key);
            }
        });
    }
}
