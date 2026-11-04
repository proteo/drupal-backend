<?php

namespace Proteo\DrupalBackend\Tests\Content;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Content\ItemPath;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

/**
 * The one place the item path rules are asserted: alias prefix, wildcard values, alias and system path.
 */
class ItemPathTest extends DescriptorTestCase
{
    private function type(string $key, string $fixture = 'blog'): ContentType
    {
        return $this->descriptor($this->fixture($fixture))->contentType($key);
    }

    /**
     * An article that can be served at its system path.
     */
    private function unaliasable(): ContentType
    {
        $config = $this->fixture('article');
        $config['content_types']['article']['fields']['nid'] = ['source' => 'drupal_internal__nid'];

        return $this->descriptor($config)->contentType('article');
    }

    /**
     * @return array<string, array{string, array<string, string>, string, string}>
     */
    public static function shapes(): array
    {
        return [
            'prefix only' => ['topic', [], 'php', '/topics/php'],
            'no prefix, one wildcard' => ['post', ['topic' => 'php'], 'dune', '/php/dune'],
            'prefix, two wildcards' => ['guide', ['topic' => 'php', 'series' => 'dune-saga'], 'part-1', '/guides/php/dune-saga/part-1'],
            'nested alias' => ['guide', ['topic' => 'php', 'series' => 'dune-saga'], 'part/1', '/guides/php/dune-saga/part/1'],
        ];
    }

    /**
     * @param  array<string, string>  $wildcards
     */
    #[DataProvider('shapes')]
    public function test_split_is_the_inverse_of_compose(string $key, array $wildcards, string $alias, string $path): void
    {
        $itemPath = ItemPath::for($this->type($key));

        $this->assertSame($path, $itemPath->compose($wildcards, $alias));
        $this->assertSame(['wildcards' => $wildcards, 'alias' => $alias], $itemPath->split($path));
    }

    public function test_compose_ignores_a_leading_slash_on_the_alias(): void
    {
        $this->assertSame('/topics/php', ItemPath::for($this->type('topic'))->compose([], '/php'));
    }

    public function test_compose_requires_every_wildcard(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing value for wildcard [series]');

        ItemPath::for($this->type('guide'))->compose(['topic' => 'php'], 'part-1');
    }

    #[DataProvider('misfits')]
    public function test_a_path_that_does_not_fit_the_structure_does_not_split(string $key, string $path): void
    {
        $itemPath = ItemPath::for($this->type($key));

        $this->assertNull($itemPath->split($path));
        $this->assertFalse($itemPath->fits($path));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function misfits(): array
    {
        return [
            'missing the prefix' => ['guide', '/other/php/dune-saga/part-1'],
            'too few segments' => ['post', '/dune'],
            'empty segment' => ['post', '/php//dune'],
            'system path of a wildcard type' => ['post', '/node/12'],
        ];
    }

    public function test_a_type_without_wildcards_takes_any_path_as_its_alias(): void
    {
        $itemPath = ItemPath::for($this->type('topic'));

        $this->assertSame(['wildcards' => [], 'alias' => 'elsewhere/php'], $itemPath->split('/elsewhere/php'));
        $this->assertTrue($itemPath->fits('/elsewhere/php'));
    }

    public function test_a_system_path_carries_no_alias_prefix(): void
    {
        $itemPath = ItemPath::for($this->unaliasable());

        $this->assertSame('/node/12', $itemPath->compose([], '/node/12'));
        $this->assertSame(['wildcards' => [], 'alias' => 'node/12'], $itemPath->split('/node/12'));
        $this->assertSame('/articles/a-title', $itemPath->compose([], 'a-title'));
    }

    public function test_system_path_detection_and_construction(): void
    {
        foreach (['/node/12', 'node/12', '/taxonomy/term/5'] as $path) {
            $this->assertTrue(ItemPath::isSystem($path), $path);
        }
        foreach (['/node/0', '/node/x', '/nodes/1', '/articles/node/1', '/node/12/edit'] as $path) {
            $this->assertFalse(ItemPath::isSystem($path), $path);
        }

        $this->assertSame('/node/7', ItemPath::for($this->type('article', 'article'))->systemPath(7));
        $this->assertSame('/taxonomy/term/7', ItemPath::for($this->type('topic'))->systemPath(7));
    }

    public function test_the_route_pattern_admits_the_types_own_system_path(): void
    {
        $this->assertSame('(?:[a-z]+)|node/[1-9][0-9]*', ItemPath::for($this->type('article', 'article'))->routePattern('[a-z]+'));
        $this->assertSame('(?:[a-z]+)|taxonomy/term/[1-9][0-9]*', ItemPath::for($this->type('topic'))->routePattern('[a-z]+'));
    }

    public function test_the_template_shows_the_shape_for_documentation(): void
    {
        $guide = ItemPath::for($this->type('guide'));
        $post = ItemPath::for($this->type('post'));

        $this->assertSame('/<alias_prefix>/<topic>/<series>/<alias>', $guide->template('<alias_prefix>'));
        $this->assertSame('/guides/<topic>/<series>/<alias>', $guide->template('guides'));
        $this->assertSame('/<topic>/<alias>', $post->template(''));
    }

    public function test_read_returns_the_alias_from_a_string_or_a_core_path_object(): void
    {
        $itemPath = ItemPath::for($this->type('topic'));

        $this->assertSame('/topics/php', $itemPath->read(['attributes' => ['path' => '/topics/php']]));
        $this->assertSame('/topics/php', $itemPath->read(['attributes' => ['path' => ['alias' => '/topics/php', 'pid' => 3, 'langcode' => 'en']]]));
    }

    public function test_read_falls_back_to_the_system_path_of_an_unaliased_item(): void
    {
        $itemPath = ItemPath::for($this->unaliasable());

        $this->assertSame('/node/42', $itemPath->read(['attributes' => ['path' => null, 'drupal_internal__nid' => '42']]));
        $this->assertSame('/node/42', $itemPath->read(['attributes' => ['path' => ['alias' => '', 'pid' => null], 'drupal_internal__nid' => 42]]));
    }

    #[DataProvider('unreadable')]
    public function test_read_is_a_bad_response_when_the_path_is_unusable(string $key, string $fixture, array $resource, string $reason): void
    {
        try {
            ItemPath::for($this->type($key, $fixture))->read($resource + ['type' => 'node--x']);
            $this->fail('Expected a bad response.');
        } catch (DrupalBadResponse $e) {
            $this->assertSame($reason, $e->context()['reason'] ?? null);
        }
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>, string}>
     */
    public static function unreadable(): array
    {
        return [
            'attribute absent' => ['topic', 'blog', ['attributes' => []], 'missing required field'],
            'attribute malformed' => ['topic', 'blog', ['attributes' => ['path' => 12]], 'missing required field'],
            'unaliased and no internal id declared' => ['topic', 'blog', ['attributes' => ['path' => null]], 'unaliased item'],
            'unaliased wildcard type' => ['post', 'blog', ['attributes' => ['path' => null]], 'unaliased item'],
            'does not fit the structure' => ['guide', 'blog', ['attributes' => ['path' => '/other/php/dune-saga/part-1']], 'path does not fit the path structure'],
        ];
    }

    public function test_read_names_the_path_that_does_not_fit(): void
    {
        try {
            ItemPath::for($this->type('post'))->read(['type' => 'node--post', 'attributes' => ['path' => '/dune']]);
            $this->fail('Expected a bad response.');
        } catch (DrupalBadResponse $e) {
            $this->assertSame('/dune', $e->context()['path']);
            $this->assertSame('{topic}/{alias}', $e->context()['path_structure']);
        }
    }

    public function test_the_internal_id_must_be_a_positive_integer(): void
    {
        $itemPath = ItemPath::for($this->unaliasable());

        $this->assertSame(5, $itemPath->internalId(['attributes' => ['drupal_internal__nid' => '5']]));
        foreach ([0, '0', 'x', null, -1, 1.5] as $bad) {
            $this->assertNull($itemPath->internalId(['attributes' => ['drupal_internal__nid' => $bad]]), var_export($bad, true));
        }
        $this->assertNull(ItemPath::for($this->type('topic'))->internalId(['attributes' => ['drupal_internal__tid' => 5]]));
    }
}
