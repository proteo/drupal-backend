<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Proteo\DrupalBackend\Tests\TestCase;

class ErrorRenderingTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        Route::get('/bad', fn () => throw new DrupalBadResponse(['reason' => 'missing required field', 'field' => 'title']));
        Route::get('/down', fn () => throw new DrupalUnavailable(['url' => 'https://cms.test/jsonapi']));
        Route::get('/missing', fn () => throw new DrupalNotFound(['reason' => 'no resource for path']));
    }

    private function inEnvironment(string $env): void
    {
        $this->app['env'] = $env;
    }

    public function test_production_renders_the_package_error_page_with_a_generic_message(): void
    {
        $this->inEnvironment('production');

        $this->get('/bad')
            ->assertStatus(502)
            ->assertSee('The content service returned an invalid response.')
            ->assertDontSee('missing required field');
    }

    public function test_production_keeps_the_retry_after_header_and_json_responses(): void
    {
        $this->inEnvironment('production');

        $this->getJson('/down')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '30')
            ->assertExactJson(['message' => 'The content service is temporarily unavailable.']);
    }

    public function test_production_renders_not_found_with_the_package_page(): void
    {
        $this->inEnvironment('production');

        $this->get('/missing')->assertNotFound()->assertSee('Not found.');
    }

    public function test_local_hands_failures_to_laravel_with_the_upstream_context(): void
    {
        $this->inEnvironment('local');
        $this->app['config']->set('app.debug', true);

        $this->getJson('/bad')
            ->assertStatus(500)
            ->assertJsonPath('exception', DrupalBadResponse::class)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '"field":"title"'));
    }

    public function test_local_renders_not_found_through_laravel_as_a_404(): void
    {
        $this->inEnvironment('local');
        $this->app['config']->set('app.debug', true);

        $this->getJson('/missing')
            ->assertNotFound()
            ->assertJsonPath('exception', 'Symfony\Component\HttpKernel\Exception\NotFoundHttpException');
    }
}
