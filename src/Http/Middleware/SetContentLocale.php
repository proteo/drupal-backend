<?php

namespace Proteo\DrupalBackend\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the application locale from the `locale` default of the matched route.
 *
 * Localized routes carry it as a default (the language code of their URL prefix); a route without one is left alone.
 * `app()->getLocale()` is the one source of truth: Livewire restores it on update requests, and nothing else is set.
 */
class SetContentLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->route()?->defaults['locale'] ?? null;

        if (is_string($locale) && $locale !== '') {
            App::setLocale($locale);
            Carbon::setLocale($locale);
        }

        return $next($request);
    }
}
