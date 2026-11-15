<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Tests\TestCase;

class LocalizedLivewireTest extends TestCase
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

    public function test_a_livewire_update_request_keeps_the_locale_of_the_page(): void
    {
        Http::fake(['*' => Http::response(['data' => [], 'jsonapi' => ['version' => '1.0'], 'meta' => ['count' => 0], 'links' => []])]);

        $page = $this->get('/es/search')->assertOk();
        $this->assertSame('es', app()->getLocale());
        $this->assertStringContainsString('action="'.url('/es/search').'"', $page->getContent());

        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $match);
        $snapshot = html_entity_decode($match[1], ENT_QUOTES);

        // The update request is a different, unprefixed endpoint: nothing but Livewire restores the locale.
        app()->setLocale('en');
        $this->postJson(route('default-livewire.update'), ['_token' => '', 'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]]], ['X-Livewire' => 'true'])
            ->assertOk();

        $this->assertSame('es', app()->getLocale());
    }
}
