<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Content\ItemLookup;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class ItemLookupTest extends DescriptorTestCase
{
    private const string UUID = 'e34b1bd7-3e4a-4fd4-95e3-1eb97741f0ce';

    private function lookup(): ItemLookup
    {
        $descriptor = $this->descriptor($this->fixture('conference'));
        $drupal = new DrupalManager($descriptor);

        // Uncached clients, as `drupal:validate` passes them.
        return new ItemLookup(fn (ContentType $type): DrupalClient => $drupal->client($descriptor->source($type->source)));
    }

    public function test_an_alias_resolves_to_the_item_of_its_type(): void
    {
        Http::fake([
            '*/router/translate-path*' => Http::response([
                'jsonapi' => ['individual' => 'https://drupal.test/jsonapi/taxonomy_term/topic/'.self::UUID, 'resourceName' => 'taxonomy_term--topic'],
                'entity' => ['bundle' => 'topic'],
            ]),
            '*/jsonapi/taxonomy_term/topic/*' => Http::response(['data' => ['type' => 'taxonomy_term--topic', 'id' => self::UUID, 'attributes' => ['name' => 'Jane', 'path' => '/topic/jane']]]),
        ]);

        $descriptor = $this->descriptor($this->fixture('conference'));
        $response = $this->lookup()->byAlias($descriptor->contentType('topic'), 'jane');

        $this->assertSame('Jane', $response->data()['attributes']['name']);
        $this->assertStringContainsString('path=/topic/jane', Http::recorded()[0][0]->url());
    }

    public function test_an_alias_of_another_resource_kind_is_not_found(): void
    {
        Http::fake(['*/router/translate-path*' => Http::response([
            'jsonapi' => ['individual' => 'https://drupal.test/jsonapi/node/talk/'.self::UUID, 'resourceName' => 'node--talk'],
            'entity' => ['bundle' => 'talk'],
        ])]);

        $this->expectException(DrupalNotFound::class);

        $this->lookup()->byAlias($this->descriptor($this->fixture('conference'))->contentType('speaker'), 'a-talk');
    }
}
