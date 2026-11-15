<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Cache\CachedDrupal;
use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Client\DecoupledRouter;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Content\ContentFetcher;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Descriptor\CacheConfig;
use Proteo\DrupalBackend\Search\SuggestionFetcher;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class LocalizedFetchingTest extends DescriptorTestCase
{
    private const string UUID = 'e34b1bd7-3e4a-4fd4-95e3-1eb97741f0ce';

    /**
     * The conference fixture, localized in en (default), es and pt-br, with talk and speaker localized.
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function config(array $override = []): array
    {
        return array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => true], 'speaker' => ['localization' => true]],
        ], $override);
    }

    private function fetcher(?array $config = null): ContentFetcher
    {
        $descriptor = $this->descriptor($config ?? $this->config());

        return new ContentFetcher(new DrupalManager($descriptor), $descriptor, new ContentMapper($descriptor, new EntityFactory($descriptor), 'https://app.test'));
    }

    /**
     * Answers every router and JSON:API request, whatever its prefix.
     */
    private function fakeDrupal(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_contains($path, '/router/translate-path')) {
                $prefix = str_starts_with($path, '/es/') ? '/es' : (str_starts_with($path, '/en/') ? '/en' : '');

                return Http::response([
                    'jsonapi' => ['individual' => "https://drupal.test$prefix/jsonapi/node/talk/".self::UUID, 'resourceName' => 'node--talk'],
                    'entity' => ['bundle' => 'talk'],
                ]);
            }

            if (! str_ends_with($path, self::UUID)) {
                return Http::response(['data' => []]);
            }

            return Http::response(['data' => ['type' => 'node--talk', 'id' => self::UUID, 'attributes' => ['title' => 'T', 'path' => '/talk/t']]]);
        });
    }

    /**
     * @return list<string> The URL (without query) of each request sent.
     */
    private function sentPaths(): array
    {
        return Http::recorded()->map(fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
    }

    // ContentFetcher

    public function test_fetching_for_a_non_default_language_goes_through_its_prefix(): void
    {
        $this->fakeDrupal();
        app()->setLocale('es');

        $this->fetcher()->item('talk', 'a-talk');

        $this->assertSame(['/es/router/translate-path', '/es/jsonapi/node/talk/'.self::UUID], $this->sentPaths());
    }

    public function test_the_alias_is_sent_unprefixed(): void
    {
        $this->fakeDrupal();
        app()->setLocale('es');

        $this->fetcher()->item('talk', 'a-talk');

        $this->assertStringContainsString('path=/a-talk', Http::recorded()[0][0]->url());
        $this->assertStringNotContainsString('path=/es', Http::recorded()[0][0]->url());
    }

    public function test_the_default_language_is_fetched_unprefixed(): void
    {
        $this->fakeDrupal();
        app()->setLocale('en');

        $this->fetcher()->item('talk', 'a-talk');

        $this->assertSame(['/router/translate-path', '/jsonapi/node/talk/'.self::UUID], $this->sentPaths());
    }

    public function test_a_source_with_its_own_default_fetches_the_site_default_under_its_prefix(): void
    {
        $this->fakeDrupal();
        $config = $this->config(['sources' => ['default' => ['localization' => ['languages' => ['en', 'pt-br'], 'default_language' => 'pt-br']]]]);

        app()->setLocale('en');
        $this->fetcher($config)->item('talk', 'a-talk');
        $this->assertSame(['/en/router/translate-path', '/en/jsonapi/node/talk/'.self::UUID], $this->sentPaths());

        Http::fake();
        $this->fakeDrupal();
        app()->setLocale('pt-br');
        $this->fetcher($config)->item('talk', 'a-talk');
        $this->assertSame(['/router/translate-path', '/jsonapi/node/talk/'.self::UUID], array_slice($this->sentPaths(), -2));
    }

    public function test_a_locale_outside_the_site_languages_falls_back_to_the_site_default(): void
    {
        $this->fakeDrupal();
        app()->setLocale('fr');

        $this->fetcher()->item('talk', 'a-talk');

        $this->assertSame('/router/translate-path', $this->sentPaths()[0]);
    }

    public function test_a_type_that_is_not_localized_ignores_the_locale(): void
    {
        $this->fakeDrupal();
        app()->setLocale('es');

        $this->fetcher()->all('topic', 1, 5);

        $this->assertSame(['/jsonapi/taxonomy_term/topic'], $this->sentPaths());
    }

    public function test_for_locale_fixes_the_language_whatever_the_request_says(): void
    {
        $this->fakeDrupal();
        app()->setLocale('pt-br');

        $this->fetcher()->forLocale('ES')->item('talk', 'a-talk');

        $this->assertSame('/es/router/translate-path', $this->sentPaths()[0]);
    }

    public function test_for_locale_leaves_the_original_fetcher_following_the_request(): void
    {
        $this->fakeDrupal();
        $fetcher = $this->fetcher();
        $fetcher->forLocale('es')->item('talk', 'a-talk');
        app()->setLocale('en');

        $fetcher->item('talk', 'a-talk');

        $this->assertSame('/router/translate-path', $this->sentPaths()[2]);
    }

    public function test_without_localization_nothing_is_prefixed(): void
    {
        $this->fakeDrupal();
        app()->setLocale('es');

        $this->fetcher($this->fixture('conference'))->item('talk', 'a-talk');

        $this->assertSame(['/router/translate-path', '/jsonapi/node/talk/'.self::UUID], $this->sentPaths());
    }

    // Router protocol

    public function test_the_router_url_carries_the_prefix_before_the_endpoint(): void
    {
        $this->assertSame('https://drupal.test/router/translate-path?path=/a/b', DecoupledRouter::translateUrl('https://drupal.test', '/a/b'));
        $this->assertSame('https://drupal.test/es/router/translate-path?path=/a/b', DecoupledRouter::translateUrl('https://drupal.test', '/a/b', 'es'));
    }

    public function test_a_prefixed_answer_is_read_under_the_prefixed_root(): void
    {
        $payload = DecoupledRouter::answer($this->descriptor($this->config())->contentType('talk'), $this->descriptor($this->config())->source('default'), self::UUID);
        $payload['jsonapi']['individual'] = 'https://drupal.test/es/jsonapi/node/talk/'.self::UUID;

        $this->assertSame('node/talk/'.self::UUID, DecoupledRouter::parse($payload, 'u', '/jsonapi', 'es')->endpoint);
    }

    public function test_the_same_alias_resolves_independently_per_language(): void
    {
        $es = '11111111-1111-1111-1111-111111111111';
        $pt = '22222222-2222-2222-2222-222222222222';
        Http::fake([
            'drupal.test/es/router/*' => Http::response(['jsonapi' => ['individual' => "https://drupal.test/es/jsonapi/node/talk/$es", 'resourceName' => 'node--talk'], 'entity' => ['bundle' => 'talk']]),
            'drupal.test/pt-br/router/*' => Http::response(['jsonapi' => ['individual' => "https://drupal.test/pt-br/jsonapi/node/talk/$pt", 'resourceName' => 'node--talk'], 'entity' => ['bundle' => 'talk']]),
        ]);
        $manager = new DrupalManager($this->descriptor($this->config()));

        $this->assertSame("node/talk/$es", $manager->source('default', 'es')->resolvePath('/shared')->endpoint);
        $this->assertSame("node/talk/$pt", $manager->source('default', 'pt-br')->resolvePath('/shared')->endpoint);
    }

    // Cache

    private function cached(string $prefix = '', string $source = 'default'): CachedDrupal
    {
        return new CachedDrupal(new DrupalClient('https://drupal.test', '/jsonapi', retries: 0, retryDelayMs: 0, prefix: $prefix), $source, cache: new CacheConfig(enabled: true), prefix: $prefix);
    }

    private function key(CachedDrupal $cached, array $parts): string
    {
        return (new \ReflectionMethod($cached, 'key'))->invoke($cached, $parts);
    }

    public function test_cache_keys_differ_per_prefix(): void
    {
        $parts = ['collection', 'node/talk', [], 15, 0];

        $this->assertNotSame($this->key($this->cached('es'), $parts), $this->key($this->cached('pt-br'), $parts));
        $this->assertNotSame($this->key($this->cached('es'), $parts), $this->key($this->cached(''), $parts));
    }

    public function test_keys_without_a_prefix_keep_their_shape(): void
    {
        $parts = ['collection', 'node/talk', ['sort' => 'title'], 15, 0];

        $this->assertSame('drupal:default:initial:'.sha1(json_encode($parts)), $this->key($this->cached(), $parts));
    }

    public function test_every_kind_of_key_carries_the_prefix(): void
    {
        $es = $this->cached('es');
        $none = $this->cached();

        foreach ([['item', 'node/talk', self::UUID, []], ['search', 'node/talk', [], 5, 0], ['path', '/a'], ['missing', '/a']] as $parts) {
            $this->assertNotSame($this->key($none, $parts), $this->key($es, $parts));
        }
    }

    public function test_one_locales_copy_never_serves_another(): void
    {
        Cache::store('array')->flush();
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->cached('es')->collection('node/talk', [], 5);
        $this->cached('pt-br')->collection('node/talk', [], 5);
        $this->cached('es')->collection('node/talk', [], 5);

        $this->assertSame(['/es/jsonapi/node/talk', '/pt-br/jsonapi/node/talk'], $this->sentPaths());
    }

    public function test_a_flush_invalidates_every_locale_of_the_source(): void
    {
        Cache::store('array')->flush();
        Http::fake(['*' => Http::response(['data' => []])]);
        $this->cached('es')->collection('node/talk', [], 5);
        $this->cached('')->collection('node/talk', [], 5);
        Http::assertSentCount(2);

        $this->cached('pt-br')->flush();
        $this->cached('es')->collection('node/talk', [], 5);
        $this->cached('')->collection('node/talk', [], 5);

        Http::assertSentCount(4);
    }

    public function test_a_flush_of_one_source_leaves_the_other_sources_locales(): void
    {
        Cache::store('array')->flush();
        Http::fake(['*' => Http::response(['data' => []])]);
        $this->cached('es', 'reviews')->collection('node/talk', [], 5);

        $this->cached('es')->flush();
        $this->cached('es', 'reviews')->collection('node/talk', [], 5);

        Http::assertSentCount(1);
    }

    public function test_the_manager_builds_one_cache_per_source_and_prefix(): void
    {
        $manager = new DrupalManager($this->descriptor($this->config()));

        $this->assertSame($manager->source('default', 'es'), $manager->source('default', 'es'));
        $this->assertNotSame($manager->source('default', 'es'), $manager->source('default', 'pt-br'));
        $this->assertSame($manager->source('default'), $manager->source());
    }

    // Fieldsets

    public function test_a_localized_type_adds_langcode_and_items_add_translations(): void
    {
        $type = $this->descriptor($this->config())->contentType('talk');

        $this->assertSame(['langcode'], $type->languageAttributes());
        $this->assertSame(['langcode', 'translations'], $type->languageAttributes(item: true));
    }

    public function test_a_type_that_is_not_localized_adds_nothing(): void
    {
        $descriptor = $this->descriptor($this->config());

        $this->assertSame([], $descriptor->contentType('topic')->languageAttributes(item: true));
        $this->assertSame([], $this->descriptor($this->fixture('conference'))->contentType('talk')->languageAttributes());
    }

    public function test_suggestions_ask_for_langcode_of_localized_types_and_their_subtitle_targets(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);
        $descriptor = $this->descriptor($this->config());

        (new SuggestionFetcher(new DrupalManager($descriptor), $descriptor))->suggest('abc');

        $fieldsets = [];
        foreach (Http::recorded() as [$request]) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $fieldsets += $query['fields'] ?? [];
        }

        $this->assertContains('langcode', explode(',', $fieldsets['node--talk']));
        $this->assertContains('langcode', explode(',', $fieldsets['node--speaker']));
        $this->assertNotContains('langcode', explode(',', $fieldsets['taxonomy_term--topic']));
    }
}
