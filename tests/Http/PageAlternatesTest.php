<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Content\Alternate;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Http\PageAlternates;
use Proteo\DrupalBackend\Tests\TestCase;

class PageAlternatesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $config = require __DIR__.'/../Fixtures/conference.php';
        $config['localization'] = ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'];
        $config['content_types']['talk']['localization'] = true;

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('drupal', array_replace_recursive($app['config']->get('drupal'), $config));
        $app['config']->set('drupal.cache.enabled', false);
    }

    private function fakeEmpty(): void
    {
        Http::fake(['*' => Http::response(['data' => [], 'jsonapi' => ['version' => '1.0'], 'meta' => ['count' => 0], 'links' => []])]);
    }

    /**
     * @return list<Alternate>
     */
    private function alternatesAfter(string $uri): array
    {
        $this->fakeEmpty();
        $this->get($uri)->assertOk();

        return alternates();
    }

    public function test_the_search_page_keeps_its_query_but_page_in_the_switch_url_only(): void
    {
        $alternates = $this->alternatesAfter('/es/search?term=rev&tab=talk&page=3&topic=a');

        $this->assertSame(['en', 'es', 'pt-br'], array_map(fn (Alternate $a): string => $a->locale, $alternates));
        $this->assertSame(url('/search'), $alternates[0]->url);
        $this->assertSame(url('/search').'?term=rev&tab=talk&topic=a', $alternates[0]->switchUrl);
        $this->assertSame(url('/pt-br/search').'?term=rev&tab=talk&topic=a', $alternates[2]->switchUrl);
        $this->assertSame(url('/pt-br/search'), $alternates[2]->url);
        $this->assertSame(['es'], array_values(array_map(fn (Alternate $a): string => $a->locale, array_filter($alternates, fn (Alternate $a): bool => $a->current))));
    }

    public function test_a_listing_of_a_localized_type_offers_each_language_of_the_type(): void
    {
        $alternates = $this->alternatesAfter('/talks');

        $this->assertSame([url('/talks'), url('/es/talks'), url('/pt-br/talks')], array_map(fn (Alternate $a): string => $a->url, $alternates));
        $this->assertTrue($alternates[0]->current);

        // A prefixed listing renders too: its `locale` default must not displace the route's other parameters.
        $this->assertTrue($this->alternatesAfter('/es/talks')[1]->current);
    }

    public function test_a_page_that_is_not_localized_has_no_alternates(): void
    {
        $this->assertSame([], $this->alternatesAfter('/topics'));
    }

    public function test_a_site_route_falls_back_to_itself_in_every_site_language(): void
    {
        Route::drupalLocalized(function (): void {
            Route::get('contact/{city}', fn () => 'ok')->name('contact');
        });
        Route::getRoutes()->refreshNameLookups();

        $alternates = $this->alternatesAfter('/es/contact/lima');

        $this->assertSame([url('/contact/lima'), url('/es/contact/lima'), url('/pt-br/contact/lima')], array_map(fn (Alternate $a): string => $a->url, $alternates));
        $this->assertSame('es', array_values(array_filter($alternates, fn (Alternate $a): bool => $a->current))[0]->locale);
    }

    public function test_a_site_without_localization_has_none(): void
    {
        $this->app['config']->set('drupal.localization', ['enabled' => false]);
        $this->app->forgetInstance(Descriptor::class);
        $this->app->forgetInstance(PageAlternates::class);

        $this->assertSame([], alternates());
    }
}
