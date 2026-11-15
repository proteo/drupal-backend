<?php

use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Descriptor\Descriptor;

if (! function_exists('localized_route')) {
    /**
     * The URL of a named route in the active (or given) locale: `{locale}.{name}` for a non-default site
     * language that has such a route, else the plain name.
     *
     * @param  mixed  $parameters  As for `route()`.
     */
    function localized_route(string $name, mixed $parameters = [], ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $localization = app(Descriptor::class)->localization;

        if (in_array($locale, $localization->nonDefaultLanguages(), true) && Route::has($locale.'.'.$name)) {
            return route($locale.'.'.$name, $parameters);
        }

        return route($name, $parameters);
    }
}
