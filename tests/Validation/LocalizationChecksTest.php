<?php

namespace Proteo\DrupalBackend\Tests\Validation;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Testing\FakesDrupal;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;
use Proteo\DrupalBackend\Validation\BackendValidator;
use Proteo\DrupalBackend\Validation\CheckResult;
use Proteo\DrupalBackend\Validation\CheckStatus;

/**
 * `drupal:validate` of a localized Source against a faked Drupal: article localized in en (default), es and pt-br.
 */
class LocalizationChecksTest extends DescriptorTestCase
{
    use FakesDrupal;

    private Descriptor $descriptor;

    /** @var list<string> The languages the sample item exists in. */
    private array $existsIn = ['en', 'es', 'pt-br'];

    /** @var list<string>|null The languages its `translations` lists; null lists every language it exists in. */
    private ?array $listed = null;

    private bool $withoutTranslations = false;

    private bool $withoutLangcode = false;

    protected function drupalDescriptor(): Descriptor
    {
        return $this->descriptor;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->descriptor = $this->descriptor(array_replace_recursive($this->fixture('article'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['article' => ['localization' => true]],
            'sources' => ['default' => ['cache_flush_webhook' => ['secret' => 'secret']]],
        ]));
        $this->app->instance(Descriptor::class, $this->descriptor);
    }

    /**
     * A Drupal that satisfies the descriptor; each override is a URL fragment (decoded) mapped to the response, or a
     * callback returning one, for the requests that should misbehave.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function backend(array $overrides = []): void
    {
        Http::swap(new Factory);

        Http::fake(function (Request $request) use ($overrides) {
            $url = urldecode($request->url());

            foreach ($overrides as $needle => $response) {
                if (str_contains($url, $needle)) {
                    return $response instanceof Closure ? $response($url) : $response;
                }
            }

            return $this->healthy($url);
        });
    }

    private function healthy(string $url): mixed
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        // `en` is the unprefixed default and `zz` is no language, so neither prefix exists.
        if (! preg_match('#^/(?:(es|pt-br)/)?(jsonapi.*|router/.+)$#', $path, $match)) {
            return Http::response('', 404);
        }

        $language = $match[1] !== '' ? $match[1] : 'en';
        $rest = $match[2];

        return match (true) {
            $rest === 'jsonapi' => Http::response(['links' => ['self' => ['href' => $url]] + $this->resourceLinks()]),
            str_starts_with($rest, 'router/') => Http::response($this->fakeAlias('article', 'e34b1bd7-3e4a-4fd4-95e3-1eb97741f0ce')),
            $rest === 'jsonapi/node/article' => Http::response($this->collection($language, $url)),
            ! str_starts_with($rest, 'jsonapi/node/article/') => Http::response($this->otherCollection($rest)),
            default => Http::response($this->fakeItem($this->entity(in_array($language, $this->existsIn, true) ? $language : $this->existsIn[0]))),
        };
    }

    /**
     * @return array<string, array{href: string}>
     */
    private function resourceLinks(): array
    {
        $links = [];

        foreach ($this->descriptor->contentTypes as $type) {
            $links[$type->resourceType()] = ['href' => 'https://cms.test/jsonapi/'.$type->collectionPath];
        }

        return $links;
    }

    /**
     * The collection of a type the localization checks leave alone.
     *
     * @return array<string, mixed>
     */
    private function otherCollection(string $rest): array
    {
        $type = array_find($this->descriptor->contentTypes, fn ($candidate): bool => $rest === 'jsonapi/'.$candidate->collectionPath);

        return $type === null ? ['data' => []] : $this->fakeCollection($type->key, 1);
    }

    /**
     * @return array<string, mixed>
     */
    private function collection(string $language, string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $wanted = (string) ($query['filter']['langcode'] ?? $language);

        return $this->fakeCollection('article', in_array($wanted, $this->existsIn, true) ? [$this->entity($wanted)] : []);
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function entity(string $language): array
    {
        $entity = $this->fakeEntity('article', ['path' => '/sample'], attributes: [
            'langcode' => $language,
            'translations' => array_fill_keys($this->listed ?? $this->existsIn, ['path' => '/sample']),
        ]);

        if ($this->withoutTranslations) {
            unset($entity[0]['attributes']['translations']);
        }

        if ($this->withoutLangcode) {
            unset($entity[0]['attributes']['langcode']);
        }

        return $entity;
    }

    /**
     * What the localization checks reported.
     *
     * @return array<string, CheckResult> By "scope / check".
     */
    private function localization(): array
    {
        $results = [];

        foreach (app(BackendValidator::class)->validate() as $result) {
            if (str_starts_with($result->check, 'Language ') || str_starts_with($result->check, 'Unknown language prefix')) {
                $results["$result->scope / $result->check"] = $result;
            }
        }

        return $results;
    }

    private function assertStatus(CheckStatus $status, string $key, array $results): CheckResult
    {
        $this->assertArrayHasKey($key, $results);
        $this->assertSame($status, $results[$key]->status, "$key: {$results[$key]->found}");

        return $results[$key];
    }

    public function test_a_healthy_localized_source_passes_every_check(): void
    {
        $this->backend();
        $results = $this->localization();

        // Three roots, the unknown prefix, and per language the listing, translations and router.
        $this->assertCount(4 + 3 * 3, $results);

        foreach ($results as $key => $result) {
            $this->assertSame(CheckStatus::Pass, $result->status, "$key: $result->found");
        }
    }

    public function test_the_whole_run_stays_clean_and_ends_with_the_source_checks(): void
    {
        $this->backend();

        foreach (app(BackendValidator::class)->validate() as $result) {
            $this->assertSame(CheckStatus::Pass, $result->status, "$result->scope / $result->check: $result->found");
        }
    }

    public function test_a_language_root_that_does_not_answer_fails_and_skips_only_that_language(): void
    {
        $this->backend(['/es/jsonapi' => Http::response('', 404)]);
        $results = $this->localization();

        $hint = $this->assertStatus(CheckStatus::Fail, 'source:default / Language root (es)', $results)->hint;
        $this->assertStringContainsString('URL prefix', (string) $hint);
        $this->assertArrayNotHasKey('article / Language es: listing', $results);
        $this->assertArrayNotHasKey('article / Language es: translations', $results);
        $this->assertStatus(CheckStatus::Pass, 'article / Language pt-br: listing', $results);
        $this->assertStatus(CheckStatus::Pass, 'article / Language en: listing', $results);
    }

    public function test_a_language_root_that_cannot_be_reached_fails(): void
    {
        $this->backend(['/pt-br/jsonapi' => fn () => throw new ConnectionException('down')]);

        $this->assertStatus(CheckStatus::Fail, 'source:default / Language root (pt-br)', $this->localization());
    }

    public function test_the_default_language_must_be_a_404_under_its_own_prefix(): void
    {
        $this->backend(['/en/jsonapi' => Http::response(['links' => []])]);
        $results = $this->localization();

        $this->assertStatus(CheckStatus::Fail, 'source:default / Language root (en)', $results);
        $this->assertArrayNotHasKey('article / Language en: listing', $results);
    }

    public function test_a_prefix_for_an_unknown_language_warns_when_drupal_answers_it(): void
    {
        $this->backend(['/zz/jsonapi' => Http::response(['links' => []])]);

        $this->assertStatus(CheckStatus::Warn, 'source:default / Unknown language prefix', $this->localization());
    }

    public function test_a_listing_with_another_language_in_it_fails(): void
    {
        $this->backend(['/es/jsonapi/node/article' => fn () => Http::response($this->fakeCollection('article', [$this->entity('es'), $this->entity('en')]))]);
        $results = $this->localization();

        $this->assertStringContainsString('en', $this->assertStatus(CheckStatus::Fail, 'article / Language es: listing', $results)->found);
        $this->assertStatus(CheckStatus::Pass, 'article / Language pt-br: listing', $results);
    }

    public function test_a_listing_that_drupal_rejects_fails(): void
    {
        $this->backend(['/es/jsonapi/node/article' => Http::response('', 400)]);

        $this->assertStatus(CheckStatus::Fail, 'article / Language es: listing', $this->localization());
    }

    public function test_a_language_without_content_warns_and_has_nothing_else_to_check(): void
    {
        $this->existsIn = ['en', 'pt-br'];
        $this->backend();
        $results = $this->localization();

        $this->assertStatus(CheckStatus::Warn, 'article / Language es: listing', $results);
        $this->assertArrayNotHasKey('article / Language es: translations', $results);
        $this->assertArrayNotHasKey('article / Language es: Decoupled Router', $results);
        $this->assertStatus(CheckStatus::Pass, 'article / Language en: translations', $results);
    }

    public function test_an_item_without_translations_or_langcode_fails(): void
    {
        $this->withoutTranslations = true;
        $this->backend();
        $this->assertStringContainsString('translations', $this->assertStatus(CheckStatus::Fail, 'article / Language es: translations', $this->localization())->found);

        $this->withoutTranslations = false;
        $this->withoutLangcode = true;
        $this->backend(['jsonapi/node/article?' => fn () => Http::response($this->fakeCollection('article', [$this->entity('es')]))]);
        $this->assertStringContainsString('langcode', $this->assertStatus(CheckStatus::Fail, 'article / Language es: translations', $this->localization())->found);
    }

    public function test_translations_must_list_every_language_the_item_exists_in(): void
    {
        $this->listed = ['es'];
        $this->backend();
        $results = $this->localization();

        $this->assertStringContainsString('en, pt-br', $this->assertStatus(CheckStatus::Fail, 'article / Language es: translations', $results)->found);
    }

    public function test_translations_that_omit_the_original_fail(): void
    {
        $this->listed = ['en', 'pt-br'];
        $this->existsIn = ['en', 'es', 'pt-br'];
        $this->backend();

        $this->assertStringContainsString('es', $this->assertStatus(CheckStatus::Fail, 'article / Language es: translations', $this->localization())->found);
    }

    public function test_a_language_the_item_is_not_served_in_need_not_be_listed(): void
    {
        $this->existsIn = ['en', 'es'];
        $this->backend();
        $results = $this->localization();

        $this->assertStatus(CheckStatus::Pass, 'article / Language es: translations', $results);
        $this->assertStatus(CheckStatus::Warn, 'article / Language pt-br: listing', $results);
    }

    public function test_an_alias_the_prefixed_router_does_not_resolve_fails(): void
    {
        $this->backend(['/es/router/translate-path' => Http::response('', 404)]);
        $results = $this->localization();

        $this->assertStatus(CheckStatus::Fail, 'article / Language es: Decoupled Router', $results);
        $this->assertStatus(CheckStatus::Pass, 'article / Language pt-br: Decoupled Router', $results);
    }

    public function test_the_alias_is_resolved_without_a_language_prefix_at_the_prefixed_router(): void
    {
        $this->backend();
        $this->localization();

        Http::assertSent(fn (Request $request): bool => urldecode($request->url()) === 'https://cms.test/es/router/translate-path?path=/sample');
    }

    public function test_an_unreachable_source_skips_every_language_check(): void
    {
        $this->backend(['https://cms.test/jsonapi' => fn () => throw new ConnectionException('down')]);

        $this->assertSame([], $this->localization());
    }

    public function test_a_source_that_is_not_localized_has_no_language_checks(): void
    {
        $this->descriptor = $this->descriptor($this->fixture('article'));
        $this->app->instance(Descriptor::class, $this->descriptor);
        $this->backend();

        $this->assertSame([], $this->localization());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/es/') || str_contains($request->url(), '/zz/'));
    }

    public function test_a_localized_source_skips_types_that_are_not_localized(): void
    {
        $this->descriptor = $this->descriptor(array_replace_recursive($this->fixture('article'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es'], 'default_language' => 'en'],
        ]));
        $this->app->instance(Descriptor::class, $this->descriptor);
        $this->backend();

        $this->assertSame(['source:default / Language root (en)', 'source:default / Language root (es)', 'source:default / Unknown language prefix'], array_keys($this->localization()));
    }
}
