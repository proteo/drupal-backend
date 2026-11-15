<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Client\JsonApiDocument;
use Proteo\DrupalBackend\Content\ContentFetcher;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Testing\FakesDrupal;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class LocalizedAliasPrefixTest extends DescriptorTestCase
{
    use FakesDrupal;

    private Descriptor $descriptor;

    protected function drupalDescriptor(): Descriptor
    {
        return $this->descriptor;
    }

    /**
     * @param  string|array<string, string>  $prefix
     */
    private function build(string|array $prefix, bool $localized = true): ContentType
    {
        $this->descriptor = $this->descriptor(array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => $localized, 'alias_prefix' => $prefix]],
        ]));

        return $this->descriptor->contentType('talk');
    }

    public function test_split_and_compose_use_the_prefix_of_the_language(): void
    {
        $type = $this->build(['en' => 'author', 'es' => 'autor', 'pt-br' => 'autor']);

        $this->assertSame('author', $type->aliasPrefix->default);
        $this->assertSame('/autor/jorge', $type->itemPath()->compose([], 'jorge', 'es'));
        $this->assertSame('/author/jorge', $type->itemPath()->compose([], 'jorge', 'en'));
        $this->assertSame('/author/jorge', $type->itemPath()->compose([], 'jorge'));
        $this->assertSame('jorge', $type->itemPath()->split('/autor/jorge', 'pt-br')['alias']);
    }

    public function test_a_language_the_map_leaves_out_uses_the_default_prefix(): void
    {
        $type = $this->build(['en' => 'author', 'es' => 'autor']);

        $this->assertSame('author', $type->aliasPrefix->for('pt-br'));
    }

    public function test_a_translated_alias_gets_the_public_url_of_its_language(): void
    {
        $type = $this->build(['en' => 'author', 'es' => 'autor', 'pt-br' => 'autor']);

        $this->assertSame('http://localhost/talk/jorge', $type->url('/author/jorge', 'en'));
        $this->assertSame('http://localhost/es/talk/jorge', $type->url('/autor/jorge', 'es'));
    }

    public function test_alternates_strip_each_languages_own_prefix(): void
    {
        $type = $this->build(['en' => 'author', 'es' => 'autor', 'pt-br' => 'autor']);
        $mapper = new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');

        $fake = $this->fakeEntity('talk', ['path' => '/author/jorge'], attributes: ['langcode' => 'en', 'translations' => [
            'es' => ['title' => 'Jorge', 'path' => '/es/autor/jorge'],
            'pt-br' => ['title' => 'Jorge', 'path' => '/pt-br/autor/jorge'],
        ]]);
        $document = new JsonApiDocument($this->fakeItem($fake));
        $mapper->fetchedFor($document, 'en');
        $urls = array_column(array_map(fn ($a): array => [$a->locale, $a->url], $mapper->entity('talk', $fake[0], $document)->alternates()), 1, 0);

        $this->assertSame(['en' => 'http://localhost/talk/jorge', 'es' => 'http://localhost/es/talk/jorge', 'pt-br' => 'http://localhost/pt-br/talk/jorge'], $urls);
    }

    public function test_a_faked_entity_uses_the_prefix_of_the_faked_language(): void
    {
        $this->build(['en' => 'author', 'es' => 'autor', 'pt-br' => 'autor']);
        $this->fakeLocale('es');

        $fake = $this->fakeEntity('talk');

        $this->assertMatchesRegularExpression('#^/autor/talk-\d+$#', $fake[0]['attributes']['path']);
        $this->assertSame('/pt-br/autor/'.basename($fake[0]['attributes']['path']), $fake[0]['attributes']['translations']['pt-br']['path']);
        $this->assertSame('/author/'.basename($fake[0]['attributes']['path']), $fake[0]['attributes']['translations']['en']['path']);
    }

    public function test_a_faked_path_outside_the_alias_prefix_is_kept_in_every_translation(): void
    {
        $this->build(['en' => 'author', 'es' => 'autor', 'pt-br' => 'autor']);
        $this->fakeLocale('es');

        $fake = $this->fakeEntity('talk', ['path' => '/custom/jorge']);

        $this->assertSame('/custom/jorge', $fake[0]['attributes']['translations']['en']['path']);
        $this->assertSame('/pt-br/custom/jorge', $fake[0]['attributes']['translations']['pt-br']['path']);
    }

    public function test_a_map_needs_a_localized_type(): void
    {
        $this->assertProblem('content_types.talk.alias_prefix: a map of languages needs a localized content type', ['en' => 'author'], false);
    }

    public function test_a_map_must_name_the_default_language(): void
    {
        $this->assertProblem("content_types.talk.alias_prefix: the map must include the site's default language [en]", ['es' => 'autor']);
    }

    public function test_a_map_cannot_name_a_language_the_type_is_not_served_in(): void
    {
        $this->assertProblem('content_types.talk.alias_prefix.fr: [fr] is not a language this content type is served in', ['en' => 'author', 'fr' => 'auteur']);
    }

    /**
     * @param  array<string, string>  $prefix
     */
    private function assertProblem(string $needle, array $prefix, bool $localized = true): void
    {
        $problems = $this->problems(array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => $localized, 'alias_prefix' => $prefix]],
        ]));

        $this->assertNotEmpty(array_filter($problems, fn (string $problem): bool => str_contains($problem, $needle)), "No problem mentions [$needle]. Got:\n".implode("\n", $problems));
    }

    public function test_a_language_prefix_equal_to_a_language_code_still_collides(): void
    {
        $problems = $this->problems(array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => true, 'alias_prefix' => ['en' => 'author', 'es' => 'pt-br']]],
        ]));

        $this->assertNotEmpty(array_filter($problems, fn (string $problem): bool => str_contains($problem, 'content_types.talk.alias_prefix: starts with [pt-br]')));
    }

    public function test_an_item_is_looked_up_under_the_prefix_of_the_requested_language(): void
    {
        $type = $this->build(['en' => 'author', 'es' => 'autor', 'pt-br' => 'autor']);
        $this->app['config']->set('drupal.cache.enabled', false);
        $this->fakeLocale('es');
        $this->fakeRouter($this->fakeEntity('talk', attributes: ['path' => '/autor/jorge']));

        $mapper = new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');
        $entity = (new ContentFetcher(new DrupalManager($this->descriptor), $this->descriptor, $mapper))->item('talk', 'jorge');

        $this->assertSame('/autor/jorge', $entity->path);
        $this->assertSame('http://localhost/es/talk/jorge', $entity->url());
        $this->assertSame('/autor/jorge', $type->itemPath()->compose([], 'jorge', 'es'));
    }

    public function test_a_bound_entity_is_looked_up_under_its_prefix_in_the_requested_language(): void
    {
        $this->descriptor = $this->descriptor(array_replace_recursive($this->fixture('blog'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es'], 'default_language' => 'en'],
            'content_types' => [
                'post' => ['localization' => true],
                'topic' => ['localization' => true, 'alias_prefix' => ['en' => 'topics', 'es' => 'temas']],
            ],
        ]));
        $this->app['config']->set('drupal.cache.enabled', false);
        $this->fakeLocale('es');
        $topic = $this->fakeEntity('topic', ['name' => 'Activismo'], attributes: ['path' => '/temas/activismo']);
        $this->fakeRouter($this->fakeEntity('post', attributes: ['path' => '/activismo/hola']), $topic);

        $mapper = new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');
        $post = (new ContentFetcher(new DrupalManager($this->descriptor), $this->descriptor, $mapper))->item('post', 'hola', ['topic' => 'activismo']);

        $this->assertSame($topic[0]['id'], $post->bound('topic')->id);
        $this->assertFalse($post->bound('topic')->isForeign());
    }
}
