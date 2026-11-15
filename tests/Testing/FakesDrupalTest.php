<?php

namespace Proteo\DrupalBackend\Tests\Testing;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Client\JsonApiDocument;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Content\File;
use Proteo\DrupalBackend\Content\Image;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\Field;
use Proteo\DrupalBackend\Descriptor\FieldType;
use Proteo\DrupalBackend\Descriptor\Relation;
use Proteo\DrupalBackend\Descriptor\RelationKind;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Testing\FakesDrupal;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class FakesDrupalTest extends DescriptorTestCase
{
    use FakesDrupal;

    private Descriptor $descriptor;

    protected function drupalDescriptor(): Descriptor
    {
        return $this->descriptor;
    }

    private function use(string $fixture): ContentMapper
    {
        $this->descriptor = $this->descriptor($this->fixture($fixture));

        return new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fixtures(): array
    {
        return ['conference' => ['conference'], 'article' => ['article'], 'blog' => ['blog'], 'maximal' => ['maximal']];
    }

    /**
     * What the fake writes for an entity is what the mapper reads back: identity, every field and every relation,
     * for every content type. The forms are tolerant of the mapper's formatting (html and excerpt are cleaned).
     */
    #[DataProvider('fixtures')]
    public function test_every_content_type_of_a_fixture_maps_back_to_what_was_faked(string $fixture): void
    {
        $mapper = $this->use($fixture);

        foreach ($this->descriptor->contentTypes as $type) {
            $entity = $this->fakeEntity($type->key);
            $resource = $entity[0];
            $mapped = $mapper->map($type->key, $resource, new JsonApiDocument($this->fakeItem($entity)));

            $this->assertSame($type->key, $mapped->type);
            $this->assertSame($resource['id'], $mapped->id, "$type->key.id");

            if ($type->hasAlias()) {
                $this->assertSame(data_get($resource['attributes'], $type->pathSource ?? 'path'), $mapped->path, "$type->key.path");
            }

            if ($type->internalIdSource() !== null) {
                $this->assertSame((int) data_get($resource['attributes'], (string) $type->internalIdSource()), $type->itemPath()->internalId($resource), "$type->key.internal id");
            }

            foreach ($type->fields as $name => $field) {
                $this->assertFieldRoundTrips($field, data_get($resource['attributes'], $field->source), $mapped->$name, "$type->key.$name");
            }

            foreach ($type->relations as $name => $relation) {
                $this->assertRelationRoundTrips($relation, $mapped->$name, "$type->key.$name");
            }
        }
    }

    private function assertFieldRoundTrips(Field $field, mixed $written, mixed $read, string $at): void
    {
        match ($field->type) {
            FieldType::String, FieldType::Date, FieldType::Integer, FieldType::Boolean, FieldType::Object => $this->assertSame($written, $read, $at),
            FieldType::Html => $this->assertStringContainsString(strip_tags((string) $written), (string) $read, $at),
            FieldType::Excerpt => $this->assertNotSame('', (string) $read, $at),
        };
    }

    private function assertRelationRoundTrips(Relation $relation, mixed $read, string $at): void
    {
        $expected = match ($relation->kind) {
            RelationKind::Content => Entity::class,
            RelationKind::Image => Image::class,
            RelationKind::File => File::class,
        };

        if ($relation->many) {
            $this->assertIsArray($read, $at);
            $this->assertCount(1, $read, $at);
            $read = $read[0];
        }

        $this->assertInstanceOf($expected, $read, $at);

        if ($relation->kind === RelationKind::Content) {
            $this->assertSame($relation->to, $read->type, $at);
        }
    }

    public function test_relations_resolve_to_one_default_resource_each(): void
    {
        $mapper = $this->use('conference');
        $entity = $this->fakeEntity('talk');

        $talk = $mapper->map('talk', $entity[0], new JsonApiDocument($this->fakeItem($entity)));

        $this->assertCount(1, $talk->speakers);
        $this->assertSame('speaker', $talk->speakers[0]->type);
        $this->assertCount(1, $talk->tracks);
        $this->assertSame('resource', $talk->slide_resources[0]->type);
        $this->assertInstanceOf(Image::class, $talk->cover);
    }

    public function test_the_path_is_written_under_the_declared_source(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['talk']['fields']['path'] = ['source' => 'meta.alias'];
        $this->descriptor = $this->descriptor($config);

        $entity = $this->fakeEntity('talk', ['path' => '/custom']);

        $this->assertSame('/custom', $entity[0]['attributes']['meta']['alias']);
        $this->assertArrayNotHasKey('path', $entity[0]['attributes']);
    }

    public function test_a_null_path_fakes_an_unaliased_item(): void
    {
        $this->use('conference');

        $entity = $this->fakeEntity('talk', ['path' => null]);

        $this->assertArrayHasKey('path', $entity[0]['attributes']);
        $this->assertNull($entity[0]['attributes']['path']);
    }

    public function test_raw_attributes_win_over_the_path_value(): void
    {
        $this->use('conference');
        $alias = ['alias' => '/raw', 'pid' => 1, 'langcode' => 'en'];

        $entity = $this->fakeEntity('talk', ['path' => '/value'], [], ['path' => $alias]);

        $this->assertSame($alias, $entity[0]['attributes']['path']);
    }

    public function test_a_declared_nid_is_written_under_its_source(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['talk']['fields']['nid'] = ['source' => 'drupal_internal__nid'];
        $this->descriptor = $this->descriptor($config);
        $mapper = new ContentMapper($this->descriptor, new EntityFactory($this->descriptor), 'https://app.test');

        $default = $this->fakeEntity('talk');
        $unaliased = $this->fakeEntity('talk', ['path' => null, 'nid' => 84]);

        $this->assertIsInt($default[0]['attributes']['drupal_internal__nid']);
        $this->assertSame('/node/84', $mapper->map('talk', $unaliased[0], new JsonApiDocument($this->fakeItem($unaliased)))->path);
    }

    public function test_nid_is_unknown_unless_the_type_declares_it(): void
    {
        $this->use('conference');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('has no field [nid]');

        $this->fakeEntity('talk', ['nid' => 84]);
    }

    public function test_values_related_resources_and_raw_attributes_override_the_defaults(): void
    {
        $mapper = $this->use('conference');
        $speaker = $this->fakeEntity('speaker', ['name' => 'Jane', 'talk_count' => 4]);
        $entity = $this->fakeEntity(
            'talk',
            ['title' => 'Custom', 'id' => 'fixed-id', 'path' => '/custom'],
            ['speakers' => [$speaker], 'tracks' => [], 'cover' => ['alt' => 'Alt', 'uri' => '/x.jpg', 'styles' => ['medium' => 'https://drupal.test/m.jpg']], 'slide_resources' => [$this->fakeEntity('resource', ['href' => 'https://www.a.test/b'])]],
            ['review_reference' => 'rev-1'],
        );

        $talk = $mapper->map('talk', $entity[0], new JsonApiDocument($this->fakeItem($entity)));

        $this->assertSame(['fixed-id', 'Custom', '/custom', 'rev-1'], [$talk->id, $talk->title, $talk->path, $talk->review_id]);
        $this->assertSame('Jane', $talk->speakers[0]->name);
        $this->assertSame(4, $talk->speakers[0]->talk_count);
        $this->assertSame([], $talk->tracks);
        $this->assertSame('Alt', $talk->cover->alt);
        $this->assertSame('https://drupal.test/m.jpg', $talk->cover->urlFor('medium'));
        $this->assertSame('https://www.a.test/b', $talk->slide_resources[0]->href);
    }

    public function test_a_fake_image_style_is_a_url_or_the_dimensions_modules_object(): void
    {
        $mapper = $this->use('conference');
        $entity = $this->fakeEntity('talk', [], ['cover' => ['styles' => [
            'medium' => ['url' => 'https://drupal.test/m.jpg', 'width' => 332, 'height' => 480],
            'large' => 'https://drupal.test/l.jpg',
        ]]]);

        $cover = $mapper->map('talk', $entity[0], new JsonApiDocument($this->fakeItem($entity)))->cover;

        $this->assertSame(['width' => 332, 'height' => 480], $cover->dimensionsFor('medium'));
        $this->assertSame('https://drupal.test/l.jpg', $cover->urlFor('large'));
        $this->assertNull($cover->dimensionsFor('large'));
    }

    public function test_a_single_relation_is_one_resource_and_can_be_left_out(): void
    {
        $mapper = $this->use('article');
        $entity = $this->fakeEntity('article');
        $without = $this->fakeEntity('article', [], ['genre' => null]);

        $this->assertSame('genre', $mapper->map('article', $entity[0], new JsonApiDocument($this->fakeItem($entity)))->genre->type);
        $this->assertNull($mapper->map('article', $without[0], new JsonApiDocument($this->fakeItem($without)))->genre);
    }

    public function test_nested_field_sources_become_nested_attributes(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['talk']['fields']['content'] = ['source' => 'description.value', 'type' => 'html'];
        $this->descriptor = $this->descriptor($config);

        $this->assertSame('<p>Content 1</p>', $this->fakeEntity('talk')[0]['attributes']['description']['value']);
    }

    public function test_unknown_values_and_relations_are_rejected(): void
    {
        $this->use('conference');

        try {
            $this->fakeEntity('talk', ['nope' => 1]);
            $this->fail('Expected an unknown field to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('nope', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->fakeEntity('talk', [], ['nope' => []]);
    }

    public function test_a_collection_holds_the_requested_entities_and_deduplicates_included(): void
    {
        $this->use('conference');
        $topic = $this->fakeEntity('topic');
        $talks = [$this->fakeEntity('talk', [], ['topics' => [$topic]]), $this->fakeEntity('talk', [], ['topics' => [$topic]])];

        $document = $this->fakeCollection('talk', $talks, hasMore: true);

        $this->assertCount(2, $document['data']);
        $this->assertCount(1, array_filter($document['included'], fn (array $r): bool => $r['type'] === 'taxonomy_term--topic'));
        $this->assertSame([], $document['meta']);
        $this->assertSame('https://drupal.test/next', $document['links']['next']['href']);
        $this->assertCount(3, $this->fakeCollection('talk', 3)['data']);
        $this->assertSame([], $this->fakeCollection('talk', 0)['data']);
    }

    public function test_an_alias_answers_what_the_client_resolves(): void
    {
        $this->use('conference');
        $source = $this->descriptor->source('default');
        Http::fake(['*' => Http::response($this->fakeAlias('track', 'uuid-1'))]);

        $path = (new DrupalClient($source->baseUrl, $source->jsonapiPath, retries: 0))->resolvePath('/track/africa');

        $this->assertSame('taxonomy_term/track/uuid-1', $path->endpoint);
        $this->assertSame('taxonomy_term--tracks', $path->resourceName);
        $this->assertSame('tracks', $path->bundle);
    }

    public function test_a_fake_entity_path_carries_its_wildcard_values(): void
    {
        $this->use('blog');

        $explicit = $this->fakeEntity('guide', ['topic' => 'php', 'series' => 'dune-saga']);
        $default = $this->fakeEntity('guide');

        $this->assertMatchesRegularExpression('{^/guides/php/dune-saga/guide-\d+$}', $explicit[0]['attributes']['path']);
        $this->assertMatchesRegularExpression('{^/guides/topic-\d+/series-\d+/guide-\d+$}', $default[0]['attributes']['path']);
    }

    public function test_the_fake_router_answers_by_alias_and_id_and_404s_the_rest(): void
    {
        $this->use('blog');
        $topic = $this->fakeEntity('topic', ['path' => '/topics/php']);
        $this->fakeRouter($topic);
        $client = new DrupalClient('https://blog.test', '/jsonapi', 5, 2, 0, 0);

        $resolved = $client->resolvePath('/topics/php');
        $this->assertSame($topic[0]['id'], $client->item($resolved->resource(), $resolved->uuid())->data()['id']);

        $this->expectException(DrupalNotFound::class);
        $client->resolvePath('/topics/other');
    }
}
