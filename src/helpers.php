<?php

use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Content\Alternate;
use Proteo\DrupalBackend\Content\ContentLocale;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Http\LocalizedRoutes;
use Proteo\DrupalBackend\Http\PageAlternates;

if (! function_exists('localized_route')) {
    /**
     * The URL of a named route in the active (or given) locale: `{locale}.{name}` for a non-default site
     * language that has such a route, else the plain name.
     *
     * @param  mixed  $parameters  As for `route()`.
     */
    function localized_route(string $name, mixed $parameters = [], ?string $locale = null): string
    {
        $localized = app(LocalizedRoutes::class)->name($name, $locale ?? (new ContentLocale(app(Descriptor::class)))->active());

        return route(Route::has($localized) ? $localized : $name, $parameters);
    }
}

if (! function_exists('alternates')) {
    /**
     * The language versions of the page being served, for a language switcher and `hreflang` links; empty when the
     * site is not localized or the page has none.
     *
     * @return list<Alternate>
     */
    function alternates(): array
    {
        return app(PageAlternates::class)->current();
    }
}
