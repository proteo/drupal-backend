<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Client\JsonApiDocument;
use Proteo\DrupalBackend\Content\ContentFetcher;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Testing\FakesDrupal;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class EntityLanguageTest extends DescriptorTestCase
{
    use FakesDrupal;

    private Descriptor $descriptor;

    protected function drupalDescriptor(): Descriptor
    {
        return $this->descriptor;
    }

    /**
     * The conference fixture localized in en (default), es and pt-br; talk and speaker are localized, topic is not.
     *
     * @param  array<string, mixed>  $override
     */
    private function localized(array $override = []): ContentMapper
    {
        $this->descriptor = $this->descriptor(array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => true], 'speaker' => ['localization' => true]],
        ], $override));

        return new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $related
     * @param  array<string, mixed>  $attributes
     */
    private function map(ContentMapper $mapper, ?string $locale, string $type, array $values = [], array $related = [], array $attributes = []): Entity
    {
        $fake = $this->fakeEntity($type, $values, $related, $attributes);
        $document = new JsonApiDocument($this->fakeItem($fake));
        $mapper->fetchedFor($document, $locale);

        return $mapper->entity($type, $fake[0], $document);
    }

    public function test_an_entity_reports_its_served_language_and_is_not_foreign_in_the_requested_locale(): void
    {
        $talk = $this->map($this->localized(), 'es', 'talk', ['path' => '/hola'], attributes: ['langcode' => 'es']);

        $this->assertSame('es', $talk->language());
        $this->assertFalse($talk->isForeign());
        $this->assertStringEndsWith('/es/talk/hola', $talk->url());
    }

    public function test_a_foreign_relation_keeps_its_own_language_and_url(): void
    {
        $mapper = $this->localized();
        $this->fakeLocale('es');
        $speaker = $this->fakeEntity('speaker', ['path' => '/ana'], attributes: ['langcode' => 'en']);

        $talk = $this->map($mapper, 'es', 'talk', ['path' => '/hola'], ['speakers' => [$speaker]]);

        $related = $talk->speakers[0];
        $this->assertFalse($talk->isForeign());
        $this->assertTrue($related->isForeign());
        $this->assertSame('en', $related->language());
        $this->assertStringEndsWith('/ana', $related->url());
        $this->assertStringNotContainsString('/es/', $related->url());
    }

    public function test_a_non_default_language_is_prefixed_outermost_before_the_path(): void
    {
        $this->localized();
        $type = $this->descriptor->contentType('talk');

        $this->assertStringEndsWith('/pt-br/talk/oi', $type->url('/oi', 'pt-br'));
        $this->assertStringEndsWith('/hi', $type->url('/hi', 'en'));
        $this->assertStringNotContainsString('/en/', $type->url('/hi', 'en'));
    }

    public function test_a_language_outside_the_types_languages_is_rejected(): void
    {
        $this->localized();

        $this->expectException(InvalidArgumentException::class);

        $this->descriptor->contentType('talk')->url('/x', 'fr');
    }

    public function test_the_prefix_follows_the_site_default_not_the_sources(): void
    {
        $this->localized(['sources' => ['default' => ['localization' => ['languages' => ['en', 'pt-br'], 'default_language' => 'pt-br']]]]);
        $type = $this->descriptor->contentType('talk');

        $this->assertStringEndsWith('/x', $type->url('/x', 'en'));
        $this->assertStringEndsWith('/pt-br/talk/x', $type->url('/x', 'pt-br'));
    }

    public function test_a_type_that_is_not_localized_is_never_foreign_and_has_the_sources_default_language(): void
    {
        $topic = $this->map($this->localized(), 'es', 'topic', attributes: ['langcode' => 'fr']);

        $this->assertFalse($topic->isForeign());
        $this->assertSame('fr', $topic->language());

        $plain = $this->map($this->localized(), 'es', 'topic');
        $this->assertSame('en', $plain->language());
        $this->assertStringNotContainsString('/es/', $plain->url());
    }

    public function test_a_site_without_localization_has_a_language_and_no_prefix(): void
    {
        $this->descriptor = $this->descriptor($this->fixture('conference'));
        $mapper = new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');

        $talk = $this->map($mapper, null, 'talk', ['path' => '/hi']);

        $this->assertSame('en', $talk->language());
        $this->assertFalse($talk->isForeign());
        $this->assertStringEndsWith('/hi', $talk->url());
    }

    public function test_an_entity_not_fetched_for_a_locale_is_never_foreign(): void
    {
        $this->assertFalse($this->map($this->localized(), null, 'talk', attributes: ['langcode' => 'es'])->isForeign());
    }

    public function test_a_document_nobody_recorded_is_mapped_as_fetched_in_the_active_locale(): void
    {
        $mapper = $this->localized();
        $this->fakeLocale('es');
        $fake = $this->fakeEntity('talk', attributes: ['langcode' => 'en']);

        // As search and related content map what they fetched: no fetchedFor() before mapping.
        $talk = $mapper->entities('talk', [$fake[0]], new JsonApiDocument($this->fakeItem($fake)))->first();

        $this->assertTrue($talk->isForeign());
    }

    public function test_the_entity_stays_immutable_and_serialises_with_its_language(): void
    {
        $talk = $this->map($this->localized(), 'es', 'talk', ['path' => '/x'], attributes: ['langcode' => 'en']);

        $copy = unserialize(serialize($talk));

        $this->assertTrue($copy->isForeign());
        $this->assertSame('en', $copy->language());

        $this->expectException(LogicException::class);
        $talk->language = 'es';
    }

    public function test_the_fetcher_stamps_the_locale_it_fetched_for(): void
    {
        $mapper = $this->localized();
        $this->fakeLocale('es');
        $this->fakeRouter(
            $this->fakeEntity('talk', ['path' => '/hola']),
            $this->fakeEntity('talk', ['path' => '/hi'], attributes: ['langcode' => 'en', 'translations' => []]),
        );

        $fetcher = new ContentFetcher(new DrupalManager($this->descriptor), $this->descriptor, $mapper);

        $this->assertFalse($fetcher->item('talk', '/hola')->isForeign());

        // An item served in another language is Not found (ADR 0009); only relations can be foreign.
        $this->expectException(DrupalNotFound::class);
        $fetcher->item('talk', '/hi');
    }

    // FakesDrupal

    public function test_fake_payloads_default_their_langcode_to_the_active_locale_or_the_source_default(): void
    {
        $this->localized();

        $this->assertSame('en', $this->fakeEntity('talk')[0]['attributes']['langcode']);

        $this->fakeLocale('pt-br');
        $this->assertSame('pt-br', $this->fakeEntity('talk')[0]['attributes']['langcode']);
        $this->assertSame('en', $this->fakeEntity('talk', attributes: ['langcode' => 'en'])[0]['attributes']['langcode']);
        $this->assertArrayNotHasKey('langcode', $this->fakeEntity('topic')[0]['attributes']);
    }

    public function test_fake_locale_sets_the_application_locale(): void
    {
        $this->localized();

        $this->fakeLocale('ES');

        $this->assertSame('es', app()->getLocale());
    }

    public function test_fake_locale_refuses_a_locale_that_is_not_a_site_language(): void
    {
        $this->localized();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('fr');

        $this->fakeLocale('fr');
    }

    public function test_fake_locale_refuses_when_localization_is_disabled(): void
    {
        $this->descriptor = $this->descriptor($this->fixture('conference'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('disabled');

        $this->fakeLocale('es');
    }

    public function test_the_router_fake_expects_the_prefixed_endpoint_of_a_localized_type(): void
    {
        $mapper = $this->localized();
        $this->fakeLocale('es');
        $talk = $this->fakeEntity('talk', ['path' => '/hola']);
        $this->fakeRouter($talk);

        $es = new ContentFetcher(new DrupalManager($this->descriptor), $this->descriptor, $mapper);
        $this->assertSame('es', $es->item('talk', '/hola')->language());

        // The default language is fetched unprefixed, which an `es` fake does not answer.
        $this->expectException(DrupalNotFound::class);
        $es->forLocale('en')->item('talk', '/hola');
    }

    private function fetchTalks(string $locale): void
    {
        $mapper = $this->localized();
        Http::fake(fn () => Http::response($this->fakeCollection('talk', 0)));

        (new ContentFetcher(new DrupalManager($this->descriptor), $this->descriptor, $mapper))->forLocale($locale)->all('talk', 1);
    }

    public function test_assert_fetched_in_locale_checks_the_prefix_and_the_langcode_filter(): void
    {
        $this->fetchTalks('es');

        $this->assertFetchedInLocale('talk', 'es');

        try {
            $this->assertFetchedInLocale('talk', 'en');
            $this->fail('A prefixed request must not satisfy the default locale.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('[talk]', $e->getMessage());
            $this->assertStringContainsString('[en]', $e->getMessage());
            $this->assertStringContainsString('/es/', $e->getMessage());
            $this->assertStringContainsString('filter[langcode]=es', $e->getMessage());
        }
    }

    public function test_assert_fetched_in_locale_expects_no_prefix_for_the_source_default(): void
    {
        $this->fetchTalks('en');

        $this->assertFetchedInLocale('talk', 'en');
        $this->expectException(AssertionFailedError::class);
        $this->assertFetchedInLocale('talk', 'es');
    }

    public function test_assert_fetched_in_locale_with_null_asserts_neither_prefix_nor_filter(): void
    {
        $this->localized();
        Http::fake(fn () => Http::response($this->fakeCollection('topic', 0)));
        (new ContentFetcher(new DrupalManager($this->descriptor), $this->descriptor, new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test')))->all('topic', 1);

        $this->assertFetchedInLocale('topic', null);

        $this->fetchTalks('es');
        $this->expectException(AssertionFailedError::class);
        $this->assertFetchedInLocale('talk', null);
    }

    public function test_assert_fetched_in_locale_names_the_type_when_nothing_was_recorded(): void
    {
        $this->localized();
        Http::fake();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('No collection request of [talk]');
        $this->assertFetchedInLocale('talk', 'es');
    }

    public function test_a_localized_fake_entity_is_translated_into_every_source_language_unless_narrowed(): void
    {
        $this->localized();

        $full = $this->fakeEntity('talk', ['path' => '/hi']);
        $this->assertSame(['en', 'es', 'pt-br'], array_keys($full[0]['attributes']['translations']));
        $this->assertSame('/es/hi', $full[0]['attributes']['translations']['es']['path']);
        $this->assertSame('/hi', $full[0]['attributes']['translations']['en']['path']);

        $partial = $this->fakeEntity('talk', attributes: ['translations' => ['es' => ['path' => '/es/hola']]]);
        $this->assertSame(['es'], array_keys($partial[0]['attributes']['translations']));

        $this->assertArrayNotHasKey('translations', $this->fakeEntity('topic')[0]['attributes']);
    }

    public function test_the_router_fake_resolves_an_alias_only_in_languages_the_entity_has(): void
    {
        $mapper = $this->localized();
        $this->fakeLocale('es');
        $this->fakeRouter(
            $this->fakeEntity('talk', ['path' => '/all']),
            $this->fakeEntity('talk', ['path' => '/only-en'], attributes: ['langcode' => 'en', 'translations' => ['en' => []]]),
            $this->fakeEntity('talk', ['path' => '/via-listed'], attributes: ['langcode' => 'en', 'translations' => ['es']]),
        );
        $fetcher = new ContentFetcher(new DrupalManager($this->descriptor), $this->descriptor, $mapper);

        $this->assertSame('es', $fetcher->item('talk', '/all')->language());
        $this->assertSame('es', $fetcher->item('talk', '/via-listed')->language());

        $this->expectException(DrupalNotFound::class);
        $fetcher->item('talk', '/only-en');
    }
}
