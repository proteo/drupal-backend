<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Http\Middleware\SetContentLocale;
use Proteo\DrupalBackend\Tests\TestCase;

class UnlocalizedRoutesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('drupal', array_replace($app['config']->get('drupal'), require __DIR__.'/../Fixtures/conference.php'));
    }

    public function test_without_localization_exactly_the_unprefixed_routes_exist_and_carry_no_locale(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $this->assertArrayNotHasKey('locale', $route->defaults, (string) $route->getName());
            $this->assertDoesNotMatchRegularExpression('/^(es|pt-br)\./', (string) $route->getName());
        }

        $this->assertFalse(Route::has('es.search'));
        $this->assertSame(url('/search'), localized_route('search'));
        $this->assertContains(SetContentLocale::class, Route::getRoutes()->getByName('search')->gatherMiddleware());
    }
}
