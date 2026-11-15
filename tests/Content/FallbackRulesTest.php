<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Client\JsonApiDocument;
use Proteo\DrupalBackend\Content\ContentFetcher;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Content\Related\Criterion;
use Proteo\DrupalBackend\Content\Related\NativeRelatedStrategy;
use Proteo\DrupalBackend\Content\Related\RelatedRequest;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Search\NativeQueries;
use Proteo\DrupalBackend\Search\NativeSearchBackend;
use Proteo\DrupalBackend\Search\SanitisedTerm;
use Proteo\DrupalBackend\Search\SearchFetcher;
use Proteo\DrupalBackend\Search\SuggestionFetcher;
use Proteo\DrupalBackend\Testing\FakesDrupal;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

/**
 * ADR 0009: lists are strict, an item not in the locale is Not found, relations are kept.
 */
class FallbackRulesTest extends DescriptorTestCase
{
    use FakesDrupal;

    private Descriptor $descriptor;

    private ContentMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->descriptor = $this->descriptor(array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => true], 'speaker' => ['localization' => true]],
        ]));
        $this->mapper = new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');
        $this->app['config']->set('drupal.cache.enabled', false);
    }

    protected function drupalDescriptor(): Descriptor
    {
        return $this->descriptor;
    }

    private function fetcher(): ContentFetcher
    {
        return new ContentFetcher(new DrupalManager($this->descriptor), $this->descriptor, $this->mapper);
    }

    /**
     * Answers every request with an empty collection and records the path and query of each.
     *
     * @return \ArrayObject<int, array{string, array<string, mixed>}>
     */
    private function recordEmpty(): \ArrayObject
    {
        $sent = new \ArrayObject;

        Http::fake(function (Request $request) use ($sent) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $sent[] = [(string) parse_url($request->url(), PHP_URL_PATH), $query];

            return Http::response(['data' => [], 'meta' => ['count' => 0], 'links' => []]);
        });

        return $sent;
    }

    /**
     * @param  \ArrayObject<int, array{string, array<string, mixed>}>  $sent
     * @return array<string, mixed>|null The query of the first request to a path ending with the collection.
     */
    private function queryOf(\ArrayObject $sent, string $path): ?array
    {
        foreach ($sent as [$sentPath, $query]) {
            if ($sentPath === $path) {
                return $query;
            }
        }

        return null;
    }

    public function test_a_listing_of_a_localized_type_is_strict_under_the_locales_prefix(): void
    {
        $sent = $this->recordEmpty();
        app()->setLocale('es');

        $this->fetcher()->all('talk', 1);

        $this->assertSame('es', $this->queryOf($sent, '/es/jsonapi/node/talk')['filter']['langcode'] ?? null);
    }

    public function test_the_default_language_is_filtered_too_and_stays_unprefixed(): void
    {
        $sent = $this->recordEmpty();
        app()->setLocale('en');

        $this->fetcher()->all('talk', 1);

        $this->assertSame('en', $this->queryOf($sent, '/jsonapi/node/talk')['filter']['langcode'] ?? null);
    }

    public function test_a_type_that_is_not_localized_is_requested_as_before(): void
    {
        $sent = $this->recordEmpty();
        app()->setLocale('es');

        $this->fetcher()->all('topic', 1);
        $this->fetcher()->options('topic');

        foreach ($sent as [$path, $query]) {
            $this->assertSame('/jsonapi/taxonomy_term/topic', $path);
            $this->assertArrayNotHasKey('langcode', $query['filter'] ?? []);
        }
    }

    public function test_filter_options_of_a_localized_type_are_strict(): void
    {
        $sent = $this->recordEmpty();
        app()->setLocale('pt-br');

        $this->fetcher()->options('speaker');

        $this->assertSame('pt-br', $this->queryOf($sent, '/pt-br/jsonapi/node/speaker')['filter']['langcode'] ?? null);
    }

    public function test_an_item_served_in_another_language_is_not_found(): void
    {
        $this->fakeLocale('es');
        $this->fakeRouter($this->fakeEntity('talk', ['path' => '/hi'], attributes: ['langcode' => 'en', 'translations' => []]));

        $this->expectException(DrupalNotFound::class);

        $this->fetcher()->item('talk', '/hi');
    }

    public function test_an_alias_the_locales_router_does_not_know_is_not_found(): void
    {
        Http::fake(fn () => Http::response(['message' => 'No route found'], 404));
        app()->setLocale('es');

        $this->expectException(DrupalNotFound::class);

        $this->fetcher()->item('talk', 'only-in-english');
    }

    public function test_a_type_that_is_not_localized_has_no_language_guard(): void
    {
        app()->setLocale('es');
        $this->fakeRouter($this->fakeEntity('topic', ['path' => '/topic/php'], attributes: ['langcode' => 'fr']));

        $this->assertSame('fr', $this->fetcher()->item('topic', 'php')->language());
    }

    public function test_suggestions_are_strict_per_localized_type_and_prefixed(): void
    {
        $sent = $this->recordEmpty();
        app()->setLocale('es');

        (new SuggestionFetcher(new DrupalManager($this->descriptor), $this->descriptor))->suggest('abc');

        $this->assertSame('es', $this->queryOf($sent, '/es/jsonapi/node/talk')['filter']['langcode'] ?? null);
        $this->assertArrayNotHasKey('langcode', $this->queryOf($sent, '/jsonapi/taxonomy_term/topic')['filter'] ?? []);
    }

    public function test_search_tabs_are_strict_per_localized_type_and_prefixed(): void
    {
        $sent = $this->recordEmpty();
        app()->setLocale('es');
        $fetcher = new SearchFetcher(
            new DrupalManager($this->descriptor),
            $this->descriptor,
            new NativeSearchBackend($this->descriptor, $this->mapper, new NativeQueries($this->descriptor->search)),
        );

        $fetcher->search(new SanitisedTerm('abc', ['abc']), 'talk', 1);

        $this->assertSame('es', $this->queryOf($sent, '/es/jsonapi/node/talk')['filter']['langcode'] ?? null);
        $this->assertArrayNotHasKey('langcode', $this->queryOf($sent, '/jsonapi/taxonomy_term/topic')['filter'] ?? []);
        $this->assertSame([], array_filter($sent->getArrayCopy(), fn (array $pair): bool => $pair[0] === '/jsonapi/node/talk'));
    }

    public function test_related_content_is_strict_in_the_locale_of_the_page(): void
    {
        $sent = $this->recordEmpty();
        app()->setLocale('es');
        $topic = $this->fakeEntity('topic', ['id' => 'c1']);
        $fake = $this->fakeEntity('talk', ['id' => 's1', 'path' => '/hola'], ['topics' => [$topic]], ['langcode' => 'es']);
        $document = new JsonApiDocument($this->fakeItem($fake));
        $this->mapper->fetchedFor($document, 'es');
        $source = $this->mapper->entity('talk', $fake[0], $document);

        (new NativeRelatedStrategy(new DrupalManager($this->descriptor), $this->descriptor, $this->mapper))
            ->related(new RelatedRequest($source, [new Criterion('topics')], ['talk'], 5));

        $this->assertSame('es', $this->queryOf($sent, '/es/jsonapi/node/talk')['filter']['langcode'] ?? null);
    }
}
