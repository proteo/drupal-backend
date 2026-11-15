<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Proteo\DrupalBackend\Client\JsonApiDocument;
use Proteo\DrupalBackend\Content\Alternate;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Testing\FakesDrupal;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class AlternatesTest extends DescriptorTestCase
{
    use FakesDrupal;

    private Descriptor $descriptor;

    protected function drupalDescriptor(): Descriptor
    {
        return $this->descriptor;
    }

    /**
     * @param  array<string, mixed>  $translations
     */
    private function talk(string $language, string $path, array $translations, ?string $fetchedFor = null, string $type = 'talk', array $overrides = []): Entity
    {
        $this->descriptor = $this->descriptor(array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => true]],
        ], $overrides));
        $mapper = new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');

        $fake = $this->fakeEntity($type, ['path' => $path], attributes: ['langcode' => $language, 'translations' => $translations]);
        $document = new JsonApiDocument($this->fakeItem($fake));
        $mapper->fetchedFor($document, $fetchedFor ?? $language);

        return $mapper->entity($type, $fake[0], $document);
    }

    /**
     * @param  list<Alternate>  $alternates
     * @return array<string, string>
     */
    private function urls(array $alternates): array
    {
        return array_column(array_map(fn (Alternate $a): array => [$a->locale, $a->url], $alternates), 1, 0);
    }

    public function test_an_item_with_every_translation_lists_each_language_with_itself_current(): void
    {
        $talk = $this->talk('es', '/hola', [
            'en' => ['title' => 'Hi', 'path' => '/hi'],
            'es' => ['title' => 'Hola', 'path' => '/es/hola'],
            'pt-br' => ['title' => 'Oi', 'path' => '/pt-br/oi'],
        ]);

        $alternates = $talk->alternates();

        $this->assertSame(['en', 'es', 'pt-br'], array_map(fn (Alternate $a): string => $a->locale, $alternates));
        $this->assertSame(['en' => 'http://localhost/talk/hi', 'es' => 'http://localhost/es/talk/hola', 'pt-br' => 'http://localhost/pt-br/talk/oi'], $this->urls($alternates));
        $this->assertSame(['pt-BR'], array_values(array_map(fn (Alternate $a): string => $a->hreflang, array_filter($alternates, fn (Alternate $a): bool => $a->locale === 'pt-br'))));
        $this->assertSame(['es'], array_values(array_map(fn (Alternate $a): string => $a->locale, array_filter($alternates, fn (Alternate $a): bool => $a->current))));
        $this->assertSame($alternates[1]->url, $alternates[1]->switchUrl);
    }

    public function test_each_alternate_carries_its_languages_path_structure(): void
    {
        $talk = $this->talk('es', '/hola', [
            'en' => ['title' => 'Hi', 'path' => '/hi'],
            'es' => ['title' => 'Hola', 'path' => '/es/hola'],
            'pt-br' => ['title' => 'Oi', 'path' => '/pt-br/oi'],
        ], overrides: ['content_types' => ['talk' => ['path_structure' => ['en' => 'talk/{alias}', 'es' => 'charla/{alias}']]]]);

        // `pt-br` is not in the map, so it keeps the default's structure.
        $this->assertSame(['en' => 'http://localhost/talk/hi', 'es' => 'http://localhost/es/charla/hola', 'pt-br' => 'http://localhost/pt-br/talk/oi'], $this->urls($talk->alternates()));
        $this->assertSame('http://localhost/es/charla/hola', $talk->url());
    }

    public function test_a_missing_translation_is_omitted_never_linked(): void
    {
        $alternates = $this->talk('en', '/hi', ['es' => ['title' => 'Hola', 'path' => '/es/hola']])->alternates();

        $this->assertSame(['en', 'es'], array_map(fn (Alternate $a): string => $a->locale, $alternates));
    }

    public function test_an_original_missing_from_translations_still_lists_itself(): void
    {
        $alternates = $this->talk('es', '/hola', ['pt-br' => ['title' => 'Oi', 'path' => '/pt-br/oi']])->alternates();

        $this->assertSame(['es', 'pt-br'], array_map(fn (Alternate $a): string => $a->locale, $alternates));
    }

    public function test_languages_outside_the_types_are_dropped(): void
    {
        $alternates = $this->talk('en', '/hi', ['fr' => ['title' => 'Salut', 'path' => '/fr/salut'], 'es' => ['title' => 'Hola', 'path' => '/es/hola']])->alternates();

        $this->assertSame(['en', 'es'], array_map(fn (Alternate $a): string => $a->locale, $alternates));
    }

    public function test_a_type_that_is_not_localized_has_no_alternates(): void
    {
        $this->assertSame([], $this->talk('en', '/php', ['es' => ['title' => 'x', 'path' => '/es/php']], type: 'topic')->alternates());
    }

    public function test_hreflang_is_bcp_47(): void
    {
        $this->assertSame('pt-BR', Alternate::bcp47('pt-br'));
        $this->assertSame('zh-Hant-TW', Alternate::bcp47('zh-hant-tw'));
        $this->assertSame('es', Alternate::bcp47('ES'));
        $this->assertSame('es-419', Alternate::bcp47('es-419'));
    }
}
