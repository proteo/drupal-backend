<?php

namespace Proteo\DrupalBackend\Testing;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Client\JsonApiDocument;
use Proteo\DrupalBackend\Content\Alternate;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\DescriptorFactory;
use Proteo\DrupalBackend\Descriptor\DescriptorSchema;
use Proteo\DrupalBackend\Descriptor\DescriptorValidator;
use Proteo\DrupalBackend\Descriptor\Relation;
use Proteo\DrupalBackend\Descriptor\RelationKind;
use Proteo\DrupalBackend\Search\SearchBackend;

/**
 * Smoke tests generated from a project's descriptor, for its own test suite.
 *
 * Use it in a Laravel test case. The descriptor comes from `config('drupal')`;
 * override `descriptorConfig()` to test another one. Page tests skip until the
 * routes they exercise are registered, then run on their own.
 */
trait DescriptorSmokeTests
{
    use FakesDrupal;

    /**
     * @return array<string, mixed>
     */
    protected function descriptorConfig(): array
    {
        return config('drupal');
    }

    protected function setUpDescriptorSmokeTests(): void
    {
        config(['drupal' => $this->descriptorConfig()]);
        $this->app->forgetInstance(Descriptor::class);
    }

    public function test_the_descriptor_passes_offline_validation(): void
    {
        $descriptor = (new DescriptorFactory)->make($this->descriptorConfig());

        $this->assertSame([], app(DescriptorValidator::class)->problems($descriptor, app(SearchBackend::class)->capabilities()));

        // Unknown keys are ignored by the package, so they warn instead of failing the test.
        foreach (DescriptorSchema::unknownKeys($this->descriptorConfig()) as $problem) {
            fwrite(STDERR, "\nWARNING drupal descriptor: $problem\n");
        }
    }

    public function test_item_pages_render_their_entity(): void
    {
        $types = array_filter(
            $this->drupalDescriptor()->contentTypes,
            fn (ContentType $type): bool => $type->served && Route::has($type->key),
        );
        $this->skipWhen($types === [], 'No item routes are registered yet.');

        foreach ($types as $type) {
            $entity = $this->fakeEntity($type->key);
            // The URL comes from the declared path source, as the site itself would link to it.
            $url = app(ContentMapper::class)->map($type->key, $entity[0], new JsonApiDocument($this->fakeItem($entity)))->url();
            $this->fakeRouter($entity, ...$this->fakeBoundEntities($type, $entity));

            $response = $this->get($url)
                ->assertOk()
                ->assertViewHas($type->key, fn (mixed $viewed): bool => $viewed instanceof Entity && $viewed->type === $type->key);

            foreach ($type->pathStructure->wildcards() as $name) {
                $response->assertViewHas($name, fn (mixed $bound): bool => $bound instanceof Entity && $bound->type === $name);
            }
        }
    }

    public function test_a_bound_resource_that_cannot_be_resolved_is_a_404(): void
    {
        $types = array_filter(
            $this->drupalDescriptor()->contentTypes,
            fn (ContentType $type): bool => $type->served && Route::has($type->key) && $type->pathStructure->wildcards() !== [],
        );
        $this->skipWhen($types === [], 'No content type has wildcard segments.');

        foreach ($types as $type) {
            $entity = $this->fakeEntity($type->key);
            $url = app(ContentMapper::class)->map($type->key, $entity[0], new JsonApiDocument($this->fakeItem($entity)))->url();
            $bound = $this->fakeBoundEntities($type, $entity);

            foreach (array_keys($bound) as $missing) {
                $this->fakeRouter($entity, ...array_diff_key($bound, [$missing => true]));

                $this->get($url)->assertNotFound();
            }
        }
    }

    /**
     * One entity per wildcard of the type, at the path the main entity's path names.
     *
     * @param  array{0: array<string, mixed>, 1: list<array<string, mixed>>}  $entity
     * @return array<string, array{0: array<string, mixed>, 1: list<array<string, mixed>>}> By wildcard name.
     */
    private function fakeBoundEntities(ContentType $type, array $entity): array
    {
        $parts = $type->itemPath()->split((string) data_get($entity[0]['attributes'], $type->pathSource ?? 'path'));
        $bound = [];

        foreach ($type->pathStructure->wildcards() as $name) {
            $target = $this->drupalDescriptor()->contentType($name);
            $bound[$name] = $this->fakeEntity($name, ['path' => $target->itemPath()->compose([], $parts['wildcards'][$name])]);
        }

        return $bound;
    }

    /**
     * Served types that are localized and have an item route in every non-default language of their Source.
     *
     * @return array<string, ContentType>
     */
    private function localizedItemTypes(): array
    {
        return array_filter(
            $this->drupalDescriptor()->contentTypes,
            fn (ContentType $type): bool => $type->served && $type->localized && Route::has($type->key) && array_all(
                $this->nonDefaultLanguages($type),
                fn (string $locale): bool => Route::has("$locale.$type->key"),
            ),
        );
    }

    /**
     * @return list<string>
     */
    private function nonDefaultLanguages(ContentType $type): array
    {
        return array_values(array_filter($type->languages, fn (string $locale): bool => $locale !== $type->siteLanguage));
    }

    public function test_localized_item_pages_render_in_their_locale(): void
    {
        $types = $this->localizedItemTypes();
        $this->skipWhen($types === [], 'No localized content type has item routes yet.');

        foreach ($types as $type) {
            foreach ($this->nonDefaultLanguages($type) as $locale) {
                $this->fakeLocale($locale);
                $entity = $this->fakeEntity($type->key);
                // Built in the locale, so it is the URL the site would link to from a page in that language.
                $url = app(ContentMapper::class)->map($type->key, $entity[0], new JsonApiDocument($this->fakeItem($entity)))->url();
                $this->fakeRouter($entity, ...$this->fakeBoundEntities($type, $entity));

                $this->assertStringStartsWith("/$locale/", parse_url($url, PHP_URL_PATH), "The URL of [$type->key] in [$locale] must carry its prefix.");

                $this->get($url)
                    ->assertOk()
                    ->assertViewHas($type->key, fn (mixed $viewed): bool => $viewed instanceof Entity && $viewed->language() === $locale && ! $viewed->isForeign());
            }
        }
    }

    public function test_a_type_that_is_not_localized_is_not_found_under_a_language_prefix(): void
    {
        $descriptor = $this->drupalDescriptor();
        $this->skipWhen(! $descriptor->localization->enabled, 'Localization is disabled in this descriptor.');

        $types = array_filter($descriptor->contentTypes, fn (ContentType $type): bool => $type->served && ! $type->localized && Route::has($type->key));
        $this->skipWhen($types === [], 'Every served content type is localized, or none has item routes yet.');

        foreach ($types as $type) {
            $entity = $this->fakeEntity($type->key);
            $path = parse_url(app(ContentMapper::class)->map($type->key, $entity[0], new JsonApiDocument($this->fakeItem($entity)))->url(), PHP_URL_PATH);
            $this->fakeRouter($entity, ...$this->fakeBoundEntities($type, $entity));

            foreach ($descriptor->localization->nonDefaultLanguages() as $locale) {
                $this->get("/$locale".$path)->assertNotFound();
            }
        }
    }

    public function test_a_localized_item_exposes_its_alternates_including_itself_and_the_default(): void
    {
        $types = $this->localizedItemTypes();
        $this->skipWhen($types === [], 'No localized content type has item routes yet.');

        foreach ($types as $type) {
            foreach ($this->nonDefaultLanguages($type) as $locale) {
                $this->fakeLocale($locale);
                $entity = $this->fakeEntity($type->key);
                $alternates = app(ContentMapper::class)->map($type->key, $entity[0], new JsonApiDocument($this->fakeItem($entity)))->alternates();
                $locales = array_map(fn (Alternate $alternate): string => $alternate->locale, $alternates);

                $this->assertSame($type->languages, $locales, "[$type->key] in [$locale] must link every language it is translated into.");
                $this->assertSame([$locale], array_values(array_map(fn (Alternate $alternate): string => $alternate->locale, array_filter($alternates, fn (Alternate $alternate): bool => $alternate->current))), "[$type->key] must flag itself as the current alternate.");
                // The default language's version is what `x-default` points at.
                $this->assertContains($type->siteLanguage, $locales);
            }
        }
    }

    public function test_listing_pages_render(): void
    {
        $types = array_filter(
            $this->drupalDescriptor()->contentTypes,
            fn (ContentType $type): bool => $type->hasListing() && Route::has($type->key.'.index'),
        );
        $this->skipWhen($types === [], 'No listing routes are registered yet.');

        foreach ($types as $type) {
            $this->resetHttpFakes();
            Http::fake(['*' => Http::response($this->fakeCollection($type->key, 2))]);

            $this->get(route($type->key.'.index'))->assertOk();
        }
    }

    public function test_the_search_page_renders(): void
    {
        $descriptor = $this->drupalDescriptor();
        $this->skipWhen(! $descriptor->search->enabled, 'Search is disabled in this descriptor.');
        $this->skipWhen(! Route::has('search'), 'The search route is not registered yet.');

        $searchable = array_key_first($descriptor->searchableTypes());
        $this->skipWhen($searchable === null, 'No content type is searchable.');
        Http::fake(['*' => Http::response($this->fakeCollection($searchable, 2))]);

        $this->get(localized_route('search', ['q' => 'smoke']))->assertOk();
    }

    public function test_the_related_component_renders_for_each_type_with_a_content_relation(): void
    {
        $types = array_filter($this->drupalDescriptor()->contentTypes, fn (ContentType $type): bool => $this->firstContentRelation($type) !== null);
        $this->skipWhen($types === [], 'No content type has a content relation.');

        foreach ($types as $type) {
            $this->resetHttpFakes();
            Http::fake(['*' => Http::response($this->fakeCollection($type->key, 2))]);
            $item = $this->fakeEntity($type->key);
            $entity = app(ContentMapper::class)->map($type->key, $item[0], new JsonApiDocument($this->fakeItem($item)));

            // An InvalidRelatedRequest here means the descriptor cannot serve the call; it must not be swallowed.
            Blade::render('<x-drupal::related :entity="$entity" :criteria="[$relation]"/>', ['entity' => $entity, 'relation' => $this->firstContentRelation($type)]);
        }

        $this->addToAssertionCount(1);
    }

    private function firstContentRelation(ContentType $type): ?string
    {
        return array_key_first(array_filter($type->relations, fn (Relation $relation): bool => $relation->kind === RelationKind::Content && $relation->to !== null));
    }

    public function test_decorators_return_extras_keyed_by_entity_id(): void
    {
        $types = array_filter($this->drupalDescriptor()->contentTypes, fn (ContentType $type): bool => $type->decorator !== null);
        $this->skipWhen($types === [], 'No content type declares a decorator.');

        $mapper = app(ContentMapper::class);

        foreach ($types as $type) {
            $document = new JsonApiDocument($this->fakeCollection($type->key, 2));
            $entities = array_map(fn (array $resource): Entity => $mapper->map($type->key, $resource, $document), $document->data());

            $extras = app($type->decorator)->decorate($entities);

            $this->assertSame([], array_diff(array_keys($extras), array_map(fn (Entity $entity): string => $entity->id, $entities)), "The decorator of [$type->key] must key its extras by entity id.");
        }
    }

    /**
     * Stubs accumulate and the first match wins, so each type needs a fresh factory.
     */
    private function resetHttpFakes(): void
    {
        Http::swap(new Factory);
    }

    private function skipWhen(bool $condition, string $reason): void
    {
        if ($condition) {
            $this->markTestSkipped($reason);
        }
    }
}
