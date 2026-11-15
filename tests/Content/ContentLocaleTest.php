<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Proteo\DrupalBackend\Content\ContentLocale;
use Proteo\DrupalBackend\Content\Translations;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

/**
 * The language rules of content: the active locale, the language a resource was served in, and its translations.
 */
class ContentLocaleTest extends DescriptorTestCase
{
    private function localized(): Descriptor
    {
        return $this->descriptor(array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => true]],
        ]));
    }

    public function test_the_active_locale_is_clamped_to_the_site_languages(): void
    {
        $descriptor = $this->localized();

        $this->assertSame('es', (new ContentLocale($descriptor, 'ES'))->active());
        $this->assertSame('en', (new ContentLocale($descriptor, 'fr'))->active());
        $this->assertNull((new ContentLocale($this->descriptor($this->fixture('conference')), 'es'))->active());
    }

    public function test_only_a_localized_type_is_requested_in_the_active_locale(): void
    {
        $locale = new ContentLocale($descriptor = $this->localized(), 'es');

        $this->assertSame('es', $locale->for($descriptor->contentType('talk')));
        $this->assertNull($locale->for($descriptor->contentType('speaker')));
    }

    public function test_a_resource_is_in_its_served_language_else_its_sources_default(): void
    {
        $talk = $this->localized()->contentType('talk');

        $this->assertSame('es', ContentLocale::served(['attributes' => ['langcode' => 'ES']]));
        $this->assertNull(ContentLocale::served(['attributes' => ['langcode' => '']]));
        $this->assertSame('es', ContentLocale::languageOf($talk, ['attributes' => ['langcode' => 'es']]));
        $this->assertSame('en', ContentLocale::languageOf($talk, ['attributes' => []]));
    }

    public function test_translations_read_alike_keyed_by_code_or_listed(): void
    {
        $keyed = Translations::from(['es' => ['path' => '/es/hola'], 'EN' => '/hello']);
        $listed = Translations::from([['langcode' => 'es', 'path' => '/es/hola'], ['langcode' => 'en', 'path' => '/hello']]);

        $this->assertSame(['es', 'en'], $keyed->codes());
        $this->assertSame(['es' => '/hola', 'en' => '/hello'], $keyed->paths());
        $this->assertSame($keyed->paths(), $listed->paths());
        $this->assertSame(['es' => '/'], Translations::from(['es' => '/es'])->paths());
        $this->assertSame(['es'], Translations::from(['es'])->codes());
        $this->assertSame([], Translations::from(['es'])->paths());
    }
}
