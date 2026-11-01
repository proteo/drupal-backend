<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Testing\FakesDrupal;
use Proteo\DrupalBackend\Tests\TestCase;

class ContentRoutesTest extends TestCase
{
    use FakesDrupal;

    protected function defineEnvironment($app): void
    {
        // The web middleware group encrypts cookies.
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('drupal', array_replace($app['config']->get('drupal'), require __DIR__.'/../Fixtures/conference.php'));
        $app['config']->set('drupal.content_types.page.routes', ['about' => '/about']);
    }

    public function test_primary_and_facet_types_get_item_and_listing_routes(): void
    {
        $this->assertSame('talk/{alias}', Route::getRoutes()->getByName('talk')->uri());
        $this->assertSame('talks', Route::getRoutes()->getByName('talk.index')->uri());
        $this->assertTrue(Route::has('speaker'));
    }

    public function test_the_item_route_renders_the_package_view_with_the_entity(): void
    {
        [$talk, $included] = $this->fakeEntity('talk', ['title' => 'Revolution Now']);
        Http::fake(fn ($request) => str_contains($request->url(), 'translate-path')
            ? Http::response($this->fakeAlias('talk', $talk['id']))
            : Http::response($this->fakeItem([$talk, $included])));

        $this->get(route('talk', basename($talk['attributes']['path'])))
            ->assertOk()
            ->assertViewIs('drupal::item')
            ->assertViewHas('talk', fn (mixed $viewed): bool => $viewed instanceof Entity && $viewed->title === 'Revolution Now')
            ->assertSee('Revolution Now');
    }

    /**
     * Declares the topic's tid and answers the path lookup with the given topic.
     *
     * @param  array<string, mixed>  $values
     * @return \ArrayObject<int, string> The URLs requested from Drupal, filled as the test runs.
     */
    private function fakeTopicBySystemPath(array $values, string $contentType = 'topic'): \ArrayObject
    {
        $this->app['config']->set('drupal.content_types.topic.fields.tid', ['source' => 'drupal_internal__tid']);
        $this->app->forgetInstance(Descriptor::class);

        [$topic, $included] = $this->fakeEntity('topic', $values);
        $requested = new \ArrayObject;

        Http::fake(function ($request) use ($topic, $included, $contentType, $requested) {
            $requested[] = urldecode($request->url());

            return str_contains($request->url(), 'translate-path')
                ? Http::response($this->fakeAlias($contentType, $topic['id']))
                : Http::response($this->fakeItem([$topic, $included]));
        });

        return $requested;
    }

    public function test_an_unaliased_item_is_served_at_its_system_path_without_the_alias_prefix(): void
    {
        $requested = $this->fakeTopicBySystemPath(['path' => null, 'tid' => 5, 'name' => 'Unaliased']);

        $this->get('/topic/taxonomy/term/5')
            ->assertOk()
            ->assertViewHas('topic', fn (Entity $topic): bool => $topic->path === '/taxonomy/term/5' && $topic->url() === url('topic/taxonomy/term/5'));

        $this->assertStringContainsString('translate-path?path=/taxonomy/term/5', $requested[0]);
    }

    public function test_a_system_path_of_another_bundle_is_not_found(): void
    {
        $this->fakeTopicBySystemPath(['path' => null, 'tid' => 5], contentType: 'track');

        $this->get('/topic/taxonomy/term/5')->assertNotFound();
    }

    public function test_a_system_path_redirects_permanently_once_the_item_has_an_alias(): void
    {
        $this->fakeTopicBySystemPath(['path' => '/topic/php', 'tid' => 5]);

        $this->get('/topic/taxonomy/term/5')->assertRedirect(url('topic/php'))->assertStatus(301);
    }

    public function test_only_the_types_own_system_path_gets_past_the_alias_pattern(): void
    {
        Http::fake();

        $this->get('/topic/node/5')->assertNotFound();
        $this->get('/talk/taxonomy/term/5')->assertNotFound();
        $this->get('/talk/node/0')->assertNotFound();
        $this->get('/talk/a/b')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_a_project_view_wins_over_the_package_view(): void
    {
        $this->app['view']->addNamespace('project', __DIR__.'/../Fixtures/views');
        $this->app['config']->set('drupal.content_types.talk.views.index', 'project::listing');
        $this->app->forgetInstance(Descriptor::class);

        $this->get(route('talk.index'))->assertOk()->assertSee('project listing');
    }

    public function test_a_malformed_alias_is_not_routed(): void
    {
        $this->get('/talk/not_an_alias')->assertNotFound();
    }

    public function test_a_page_route_is_named_after_its_slug_and_renders_the_package_view(): void
    {
        [$page, $included] = $this->fakeEntity('page', ['title' => 'About Us']);
        Http::fake(fn ($request) => str_contains($request->url(), 'translate-path')
            ? Http::response($this->fakeAlias('page', $page['id']))
            : Http::response($this->fakeItem([$page, $included])));

        $this->assertSame(url('/about'), route('page.about'));

        $this->get('/about')
            ->assertOk()
            ->assertViewIs('drupal::page')
            ->assertViewHas('page', fn (mixed $viewed): bool => $viewed instanceof Entity && $viewed->type === 'page')
            ->assertSee('About Us');
    }
}
