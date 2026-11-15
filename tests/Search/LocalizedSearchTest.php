<?php

namespace Proteo\DrupalBackend\Tests\Search;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Search\NativeQueries;
use Proteo\DrupalBackend\Search\NativeSearchBackend;
use Proteo\DrupalBackend\Search\SanitisedTerm;
use Proteo\DrupalBackend\Search\SearchFetcher;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class LocalizedSearchTest extends DescriptorTestCase
{
    /**
     * Talk is localized; workshop, topic and track are not.
     *
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => true]],
        ]);
    }

    /**
     * @return list<array{string, array<string, mixed>}> Path and query of every request sent.
     */
    private function search(string $locale): array
    {
        app()->setLocale($locale);
        $descriptor = $this->descriptor($this->config());
        Http::fake(fn (Request $request) => Http::response(['data' => [], 'meta' => ['count' => 0], 'links' => []]));

        (new SearchFetcher(
            new DrupalManager($descriptor),
            $descriptor,
            new NativeSearchBackend($descriptor, new ContentMapper($descriptor, new EntityFactory($descriptor), 'https://app.test'), new NativeQueries($descriptor->search)),
        ))->search(new SanitisedTerm('cafe', ['cafe']), 'talk', 1);

        return Http::recorded()->map(function (array $pair): array {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return [(string) parse_url($pair[0]->url(), PHP_URL_PATH), $query];
        })->all();
    }

    public function test_a_localized_tab_is_prefixed_and_filtered_by_language(): void
    {
        foreach ($this->search('es') as [$path, $query]) {
            if (str_contains($path, '/node/talk') || str_ends_with($path, '/talk')) {
                $this->assertStringStartsWith('/es/', $path);
                $this->assertSame('es', $query['filter']['langcode']);
            }
        }
    }

    public function test_a_tab_that_is_not_localized_is_unprefixed_and_unfiltered(): void
    {
        $others = array_filter($this->search('es'), fn (array $request): bool => ! str_ends_with($request[0], '/talk'));

        $this->assertNotEmpty($others);

        foreach ($others as [$path, $query]) {
            $this->assertStringStartsNotWith('/es/', $path);
            $this->assertArrayNotHasKey('langcode', $query['filter'] ?? []);
        }
    }

    public function test_the_default_language_is_unprefixed_but_still_filtered(): void
    {
        foreach ($this->search('en') as [$path, $query]) {
            $this->assertStringStartsNotWith('/en/', $path);

            if (str_ends_with($path, '/talk')) {
                $this->assertSame('en', $query['filter']['langcode']);
            }
        }
    }
}
