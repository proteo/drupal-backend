<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Http\LocalizedRoutes;
use Proteo\DrupalBackend\Http\Middleware\SetContentLocale;
use Proteo\DrupalBackend\Tests\TestCase;

class LocalizedRoutesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('drupal', array_replace_recursive($app['config']->get('drupal'), $this->config()));
        $app['config']->set('drupal.cache.enabled', false);
    }

    /**
     * @return array<string, mixed>
     */
    protected function config(): array
    {
        $config = require __DIR__.'/../Fixtures/conference.php';

        $config['localization'] = ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'];
        $config['content_types']['talk']['localization'] = true;
        $config['content_types']['page']['localization'] = true;
        $config['content_types']['page']['routes'] = [
            'home' => '/',
            'about' => ['en' => '/about', 'es' => '/acerca-de'],
        ];

        return $config;
    }

    /**
     * @return list<string>
     */
    private function uris(string $name): array
    {
        return array_map(fn (string $locale): string => Route::getRoutes()->getByName($locale.$name)?->uri() ?? '-', ['', 'es.', 'pt-br.']);
    }

    public function test_every_localized_type_is_registered_per_non_default_language(): void
    {
        $this->assertSame(['talk/{alias}', 'es/talk/{alias}', 'pt-br/talk/{alias}'], $this->uris('talk'));
        $this->assertSame(['talks', 'es/talks', 'pt-br/talks'], $this->uris('talk.index'));
        $this->assertSame(['search', 'es/search', 'pt-br/search'], $this->uris('search'));
        $this->assertSame(['search/suggest', 'es/search/suggest', 'pt-br/search/suggest'], $this->uris('search.suggest'));
    }

    public function test_a_route_name_is_prefixed_only_for_a_non_default_language_and_strips_back(): void
    {
        $routes = app(LocalizedRoutes::class);

        // The default language and a language the site does not have keep the plain name.
        $this->assertSame(
            ['talk', 'talk', 'es.talk', 'pt-br.talk', 'talk'],
            array_map(fn (?string $locale): string => $routes->name('talk', $locale), [null, 'en', 'es', 'pt-br', 'fr']),
        );
        $this->assertSame('talk.index', $routes->baseName('pt-br.talk.index'));
        $this->assertSame('talk.index', $routes->baseName('talk.index'));

        foreach (['es', 'pt-br'] as $locale) {
            $this->assertSame($locale, Route::getRoutes()->getByName($routes->name('talk', $locale))->defaults['locale']);
        }
        $this->assertSame('en', Route::getRoutes()->getByName('talk')->defaults['locale']);
    }

    public function test_page_routes_resolve_per_locale_and_fall_back_to_the_default_url(): void
    {
        $this->assertSame(['about', 'es/acerca-de', 'pt-br/about'], $this->uris('page.about'));
        $this->assertSame(['/', 'es', 'pt-br'], $this->uris('page.home'));
    }

    public function test_types_that_are_not_localized_and_the_webhook_get_no_prefixed_routes(): void
    {
        $this->assertTrue(Route::has('topic'));
        $this->assertFalse(Route::has('es.topic'));
        $this->assertFalse(Route::has('es.topic.index'));
        $this->assertFalse(Route::has('es.hooks.drupal'));
    }

    public function test_prefixed_groups_are_registered_before_the_unprefixed_ones(): void
    {
        $names = array_map(fn (LaravelRoute $route): ?string => $route->getName(), Route::getRoutes()->getRoutes());

        $this->assertLessThan(array_search('talk', $names, true), array_search('es.talk', $names, true));
    }

    public function test_the_default_language_code_and_non_localized_paths_are_not_found_under_a_prefix(): void
    {
        $this->get('/en/talk/x')->assertNotFound();
        $this->get('/es/topic/x')->assertNotFound();
        $this->get('/es/topics')->assertNotFound();
    }

    public function test_the_localized_home_is_reached_at_the_language_root(): void
    {
        $this->assertSame('es.page.home', Route::getRoutes()->match(Request::create('/es'))->getName());
        $this->assertSame('page.home', Route::getRoutes()->match(Request::create('/'))->getName());
    }

    public function test_the_middleware_sets_the_locale_from_the_route_default(): void
    {
        Http::fake(['*' => Http::response(['data' => [], 'jsonapi' => ['version' => '1.0'], 'meta' => ['count' => 0], 'links' => []])]);

        $this->get('/pt-br/talks');
        $this->assertSame('pt-br', app()->getLocale());
        $this->assertStringStartsWith('pt', Carbon::getLocale());
        $this->assertNotSame('en', Carbon::getLocale());

        $this->get('/talks');
        $this->assertSame('en', app()->getLocale());
    }

    public function test_the_middleware_leaves_a_route_without_a_locale_alone(): void
    {
        app()->setLocale('fr');
        $request = Request::create('/x');
        $request->setRouteResolver(fn () => (new LaravelRoute('GET', '/x', fn () => null)));

        (new SetContentLocale)->handle($request, fn () => response('ok'));

        $this->assertSame('fr', app()->getLocale());
    }

    public function test_the_middleware_follows_routes_middleware_on_every_group(): void
    {
        foreach (['talk', 'es.talk', 'search', 'es.search.suggest', 'es.page.home'] as $name) {
            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains(SetContentLocale::class, $middleware, $name);
            $this->assertLessThan(array_search(SetContentLocale::class, $middleware, true), array_search('web', $middleware, true), $name);
        }

        $this->assertNotContains(SetContentLocale::class, Route::getRoutes()->getByName('hooks.drupal')->gatherMiddleware());
    }

    public function test_drupal_localized_registers_the_closure_once_per_site_language(): void
    {
        Route::drupalLocalized(function (): void {
            Route::get('contact', fn () => app()->getLocale())->name('contact');
            Route::get('/', fn () => 'home')->name('home');
        });

        Route::getRoutes()->refreshNameLookups();

        $this->assertSame(['contact', 'es/contact', 'pt-br/contact'], $this->uris('contact'));
        $this->assertSame(['/', 'es', 'pt-br'], $this->uris('home'));
        $this->get('/es/contact')->assertOk()->assertSee('es');
        $this->get('/contact')->assertOk()->assertSee('en');
        $this->get('/en/contact')->assertNotFound();
    }

    public function test_localized_route_picks_the_active_locale_and_falls_back_to_the_plain_name(): void
    {
        $this->assertSame(url('/search'), localized_route('search'));

        app()->setLocale('es');
        $this->assertSame(url('/es/search?tab=talk'), localized_route('search', ['tab' => 'talk']));
        $this->assertSame(url('/pt-br/talks'), localized_route('talk.index', [], 'pt-br'));
        $this->assertSame(url('/search'), localized_route('search', [], 'en'));
        // No prefixed route exists for a type that is not localized.
        $this->assertSame(url('/topics'), localized_route('topic.index'));
        $this->assertSame(url('/talk/x'), localized_route('talk', 'x', 'fr'));
    }

    public function test_route_cache_compiles(): void
    {
        $this->artisan('route:cache')->assertSuccessful();
        $this->artisan('route:clear')->assertSuccessful();
    }
}
