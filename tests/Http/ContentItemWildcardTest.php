<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Content\ContentFetcher;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\Extras;
use Proteo\DrupalBackend\Content\ItemPath;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Tests\TestCase;

class ContentItemWildcardTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('drupal', array_replace($app['config']->get('drupal'), require __DIR__.'/../Fixtures/blog.php'));
    }

    public function test_wildcard_types_get_no_system_path_pattern(): void
    {
        $this->assertStringNotContainsString('node/', (string) Route::getRoutes()->getByName('post')->wheres['alias']);
        $this->assertStringContainsString('node/', (string) Route::getRoutes()->getByName('series')->wheres['alias']);
    }

    public function test_the_controller_passes_wildcards_by_name_and_exposes_bound_entities(): void
    {
        $descriptor = $this->app->make(Descriptor::class);
        $topic = new Entity($descriptor->contentType('topic'), '2', '/topics/php', ['name' => 'PHP']);
        $extras = new Extras;
        $entity = new Entity($descriptor->contentType('post'), '1', '/php/dune', ['title' => 'Dune'], $extras);
        $extras->bind('post', '1', ['topic' => $topic]);
        $this->mock(ContentFetcher::class)
            ->shouldReceive('item')->once()->with('post', 'dune', ['topic' => 'php'])->andReturn($entity);

        $this->get('/php/dune')
            ->assertOk()
            ->assertViewHas('topic', fn (Entity $topic): bool => $topic->name === 'PHP')
            ->assertViewHas('post', $entity);
    }

    public function test_a_wildcard_failing_the_alias_pattern_is_a_404_before_any_drupal_request(): void
    {
        Http::fake();
        $this->mock(ContentFetcher::class)->shouldNotReceive('item');

        $this->get('/PHP_Bad/dune')->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_a_system_path_is_not_an_alias_of_a_wildcard_type(): void
    {
        $this->mock(ContentFetcher::class)->shouldNotReceive('item');

        $this->get('/php/node/12')->assertNotFound();
    }

    public function test_url_equals_the_route_for_the_stored_path(): void
    {
        $descriptor = $this->app->make(Descriptor::class);
        $guide = new Entity($descriptor->contentType('guide'), '1', '/guides/php/dune-saga/part-1', ['title' => 'Part 1']);
        $post = new Entity($descriptor->contentType('post'), '2', '/php/dune', ['title' => 'Dune']);

        $this->assertSame(route('guide', ['topic' => 'php', 'series' => 'dune-saga', 'alias' => 'part-1']), $guide->url());
        $this->assertSame(route('post', ['topic' => 'php', 'alias' => 'dune']), $post->url());
    }

    public function test_a_path_that_does_not_fit_the_structure_is_a_bad_response(): void
    {
        $descriptor = $this->app->make(Descriptor::class);

        foreach ([['post', '/dune'], ['guide', '/other/php/dune-saga/part-1'], ['post', '/node/12']] as [$key, $path]) {
            try {
                ItemPath::for($descriptor->contentType($key))->read(['type' => 'node--x', 'attributes' => ['path' => $path]]);
                $this->fail("Path [$path] should not fit [$key].");
            } catch (DrupalBadResponse $e) {
                $this->assertSame($path, $e->context()['path'] ?? null);
            }
        }
    }
}
