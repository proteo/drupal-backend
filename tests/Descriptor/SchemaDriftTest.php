<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use Proteo\DrupalBackend\Descriptor\DescriptorFactory;
use Proteo\DrupalBackend\Descriptor\DescriptorSchema;
use Throwable;

/**
 * Keeps the schema, which lists every key, and the factory, which reads them, in step. The maximal
 * fixture sets every key of the schema; each of its keys must change what the factory builds.
 */
class SchemaDriftTest extends DescriptorTestCase
{
    /**
     * Keys whose value equals what the factory assumes when the key is absent, so removing them changes nothing.
     */
    private const array DEFAULTS = [
        'default_source',
        'destinations.submissions.auth.type',
    ];

    public function test_the_maximal_fixture_is_accepted(): void
    {
        $config = $this->fixture('maximal');

        $this->assertSame([], DescriptorSchema::unknownKeys($config));
        $this->assertSame([], $this->problems($config));
    }

    public function test_every_key_of_the_schema_is_set_in_the_maximal_fixture(): void
    {
        $set = array_column($this->keys(DescriptorSchema::tree(), $this->fixture('maximal')), 'pattern');

        $this->assertSame([], array_values(array_diff($this->leaves(DescriptorSchema::tree()), $set)), 'Schema keys the maximal fixture does not set.');
    }

    public function test_every_key_in_the_maximal_fixture_is_read_by_the_factory(): void
    {
        $config = $this->fixture('maximal');
        $serialized = serialize((new DescriptorFactory)->make($config));
        $unread = [];

        foreach ($this->keys(DescriptorSchema::tree(), $config) as ['path' => $path]) {
            if (in_array($path, self::DEFAULTS, true)) {
                continue;
            }

            try {
                $same = serialize((new DescriptorFactory)->make($this->without($config, $path))) === $serialized;
            } catch (Throwable) {
                $same = false;
            }

            if ($same) {
                $unread[] = $path;
            }
        }

        $this->assertSame([], $unread, 'Keys the factory does not read, or that equal their default.');
    }

    /**
     * The schema's leaves, as patterns with `*` for any name.
     *
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    private function leaves(array $node, string $at = ''): array
    {
        $leaves = [];

        foreach ($node as $key => $child) {
            $path = $at === '' ? (string) $key : "$at.$key";

            if (is_array($child) && $child !== ['*' => true]) {
                array_push($leaves, ...$this->leaves($child, $path));
            } else {
                $leaves[] = $path;
            }
        }

        return $leaves;
    }

    /**
     * The keys a config sets, as concrete paths with the schema pattern each matches. A list or a
     * map the package does not look inside counts as one key.
     *
     * @param  array<string, mixed>  $node
     * @param  array<array-key, mixed>  $config
     * @return list<array{path: string, pattern: string}>
     */
    private function keys(array $node, array $config, string $path = '', string $pattern = ''): array
    {
        $keys = [];

        foreach ($config as $key => $value) {
            $next = $node[$key] ?? $node['*'] ?? null;

            if ($next === null) {
                continue;
            }

            $at = $path === '' ? (string) $key : "$path.$key";
            $as = ($pattern === '' ? '' : "$pattern.").(array_key_exists($key, $node) ? $key : '*');

            if (is_array($next) && $next !== ['*' => true] && is_array($value)) {
                array_push($keys, ...$this->keys($next, $value, $at, $as));
            } else {
                $keys[] = ['path' => $at, 'pattern' => $as];
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function without(array $config, string $path): array
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $ref = &$config;

        foreach ($parts as $part) {
            $ref = &$ref[$part];
        }

        unset($ref[$last]);

        return $config;
    }
}
