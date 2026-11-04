<?php

namespace Proteo\DrupalBackend\Tests\Client;

use Proteo\DrupalBackend\Client\DecoupledRouter;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

/**
 * The client parses what the fakes compose, and the fakes recognise what the client asks.
 */
class DecoupledRouterTest extends DescriptorTestCase
{
    public function test_an_answer_parses_back_to_the_resource_it_was_composed_for(): void
    {
        $descriptor = $this->descriptor($this->fixture('conference'));

        foreach (['talk', 'topic', 'review'] as $key) {
            $type = $descriptor->contentType($key);
            $source = $descriptor->source($type->source);

            $resolved = DecoupledRouter::parse(DecoupledRouter::answer($type, $source, 'uuid-1'), 'url', $source->jsonapiPath);

            $this->assertSame($type->collectionPath, $resolved->resource(), $key);
            $this->assertSame('uuid-1', $resolved->uuid(), $key);
            $this->assertSame($type->resourceType(), $resolved->resourceName, $key);
            $this->assertSame($type->bundle, $resolved->bundle, $key);
        }
    }

    public function test_a_request_gives_back_the_alias_it_asked_about(): void
    {
        foreach (['/talk/dune', '/talks/a b/c&d', '/node/12', '/thé/ça'] as $alias) {
            $url = DecoupledRouter::translateUrl('https://drupal.test', $alias);

            $this->assertTrue(DecoupledRouter::isTranslation($url), $alias);
            $this->assertSame($alias, DecoupledRouter::aliasIn($url), $alias);
        }

        $this->assertFalse(DecoupledRouter::isTranslation('https://drupal.test/jsonapi/node/talk'));
    }

    public function test_an_answer_without_a_resource_is_not_found(): void
    {
        $this->expectException(DrupalNotFound::class);

        DecoupledRouter::parse(['jsonapi' => ['individual' => '']], 'url', '/jsonapi');
    }

    public function test_an_answer_outside_the_json_api_root_is_a_bad_response(): void
    {
        $this->expectException(DrupalBadResponse::class);

        DecoupledRouter::parse(['jsonapi' => ['individual' => 'https://drupal.test/elsewhere/node/talk/1', 'resourceName' => 'node--talk'], 'entity' => ['bundle' => 'talk']], 'url', '/jsonapi');
    }
}
