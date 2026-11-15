<?php

namespace Proteo\DrupalBackend\Tests\Http;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Proteo\DrupalBackend\Client\JsonApiDocument;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Content\Extras;
use Proteo\DrupalBackend\Content\ProvidesSeo;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Http\SeoFactory;
use Proteo\DrupalBackend\Testing\FakesDrupal;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;
use RalphJSmit\Laravel\SEO\Support\AlternateTag;
use RalphJSmit\Laravel\SEO\Support\SEOData;

/**
 * ralphjsmit/laravel-seo is only suggested, so these run in their own process with the two classes the
 * factory touches stubbed after the shape of the package's.
 */
class SeoFactoryAlternatesTest extends DescriptorTestCase
{
    use FakesDrupal;

    private Descriptor $descriptor;

    protected function drupalDescriptor(): Descriptor
    {
        return $this->descriptor;
    }

    protected function setUp(): void
    {
        parent::setUp();

        eval('namespace RalphJSmit\Laravel\SEO\Support; class AlternateTag { public function __construct(public string $locale, public string $url) {} }');
        eval('namespace RalphJSmit\Laravel\SEO\Support; class SEOData { public function __construct(public ?string $title = null, public ?string $description = null, public ?string $author = null, public ?string $image = null, public ?string $url = null, public ?string $locale = null, public ?string $canonical_url = null, public ?array $alternates = null) {} }');
    }

    private function talk(string $language, string $path, array $translations, bool $own = false, string $type = 'talk'): Entity
    {
        $config = array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => true]],
        ]);
        $this->descriptor = $this->descriptor($config);
        $this->descriptor = $this->descriptor(array_replace_recursive($config, ['content_types' => [$type => ['seo' => ['title' => $type === 'talk' ? 'title' : 'name']]]]));
        $mapper = new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');

        $fake = $this->fakeEntity($type, ['path' => $path] + ($type === 'talk' ? ['title' => 'A talk'] : []), attributes: ['langcode' => $language, 'translations' => $translations]);
        $document = new JsonApiDocument($this->fakeItem($fake));
        $mapper->fetchedFor($document, $language);

        $entity = $mapper->entity($type, $fake[0], $document);

        return ! $own ? $entity : new readonly class($this->descriptor->contentType($type), $entity->id, $entity->path, [], new Extras, $language, $language, $translations) extends Entity implements ProvidesSeo
        {
            public function seo(): object
            {
                return new SEOData(title: 'Own');
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(SEOData $seo): array
    {
        return [
            'title' => $seo->title,
            'url' => $seo->url,
            'locale' => $seo->locale,
            'canonical_url' => $seo->canonical_url,
            'alternates' => array_map(fn (AlternateTag $tag): array => [$tag->locale, $tag->url], $seo->alternates ?? []),
        ];
    }

    #[RunInSeparateProcess]
    public function test_the_type_map_fills_locale_canonical_and_alternates_with_x_default(): void
    {
        $talk = $this->talk('es', '/hola', [
            'en' => ['title' => 'Hi', 'path' => '/hi'],
            'es' => ['title' => 'Hola', 'path' => '/es/hola'],
            'pt-br' => ['title' => 'Oi', 'path' => '/pt-br/oi'],
        ]);

        $this->assertSame([
            'title' => 'A talk',
            'url' => 'http://localhost/es/talk/hola',
            'locale' => 'es',
            'canonical_url' => 'http://localhost/es/talk/hola',
            'alternates' => [
                ['en', 'http://localhost/talk/hi'],
                ['es', 'http://localhost/es/talk/hola'],
                ['pt-BR', 'http://localhost/pt-br/talk/oi'],
                ['x-default', 'http://localhost/talk/hi'],
            ],
        ], $this->snapshot((new SeoFactory)->for($talk, $this->descriptor->contentType('talk'))));
    }

    #[RunInSeparateProcess]
    public function test_x_default_is_left_out_without_a_default_language_version(): void
    {
        $talk = $this->talk('es', '/hola', ['pt-br' => ['title' => 'Oi', 'path' => '/pt-br/oi']]);

        $tags = $this->snapshot((new SeoFactory)->for($talk, $this->descriptor->contentType('talk')))['alternates'];

        $this->assertSame([['es', 'http://localhost/es/talk/hola'], ['pt-BR', 'http://localhost/pt-br/talk/oi']], $tags);
    }

    #[RunInSeparateProcess]
    public function test_a_type_that_is_not_localized_gets_a_locale_and_canonical_but_no_alternates(): void
    {
        $topic = $this->talk('en', '/topic/php', ['es' => ['title' => 'x', 'path' => '/es/php']], type: 'topic');

        $seo = $this->snapshot((new SeoFactory)->for($topic, $this->descriptor->contentType('topic')));

        $this->assertSame('en', $seo['locale']);
        $this->assertSame([], $seo['alternates']);
    }

    #[RunInSeparateProcess]
    public function test_an_entitys_own_seo_wins_and_only_the_null_language_fields_are_filled(): void
    {
        $talk = $this->talk('es', '/hola', ['en' => ['title' => 'Hi', 'path' => '/hi']], own: true);

        $seo = $this->snapshot((new SeoFactory)->for($talk, $this->descriptor->contentType('talk')));

        $this->assertSame('Own', $seo['title']);
        $this->assertNull($seo['url']);
        $this->assertSame('es', $seo['locale']);
        $this->assertSame('http://localhost/es/talk/hola', $seo['canonical_url']);
        $this->assertCount(3, $seo['alternates']);
    }
}
