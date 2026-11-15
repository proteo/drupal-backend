<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * Every key of the `drupal` config, by path: the one place that says which keys exist.
 * Unknown keys are reported against it. The factory reads the keys as it normalises them;
 * a test keeps the two in step by checking that every key listed here is read.
 *
 * In a tree, `true` is a leaf (a scalar, a list, or a map the package does not
 * look inside) and the `*` key stands for any name the project chooses.
 */
final class DescriptorSchema
{
    /**
     * The top-level settings of `config/drupal.php` that the provider merges as defaults;
     * everything else in the shipped file is an example that only a published copy has.
     *
     * @var list<string>
     */
    public const array INFRASTRUCTURE_KEYS = ['connect_timeout', 'timeout', 'retries', 'retry_delay_ms', 'cache', 'related'];

    /**
     * @return array<string, mixed>
     */
    public static function tree(): array
    {
        $source = [
            'base_url' => true,
            'jsonapi_path' => true,
            'files_path' => true,
            'frontend_url' => true,
            'cache_flush_webhook' => ['secret' => true, 'tolerance' => true],
            'flush_cache' => ['also' => ['sources' => true]],
            // A subset of the site's languages and its own default, or false for a monolingual Source.
            'localization' => ['languages' => true, 'default_language' => true],
            // Per-Source HTTP overrides of the shared settings above.
            'timeout' => true,
            'connect_timeout' => true,
            'retries' => true,
            'retry_delay_ms' => true,
        ];

        $destination = [
            'source' => true,
            'base_url' => true,
            'jsonapi_path' => true,
            'timeout' => true,
            'connect_timeout' => true,
            'auth' => ['type' => true, 'username' => true, 'password' => true],
            'localization' => ['languages' => true],
        ];

        $type = [
            'role' => true,
            'entity_type' => true,
            'bundle' => true,
            'source' => true,
            'collection_path' => true,
            'path_structure' => true,
            'alias_prefix' => true,
            'listing' => ['path' => true, 'per_page' => true, 'default_sort' => true],
            'fields' => ['*' => ['source' => true, 'type' => true, 'required' => true, 'length' => true]],
            'relations' => ['*' => [
                'type' => true, 'via' => true, 'to' => true, 'many' => true, 'optional' => true, 'image_field' => true,
            ]],
            'includes' => ['*' => true],
            'search' => [
                'enabled' => true,
                'title_attribute' => true,
                'sorts' => ['*' => true],
                'filters' => ['*' => [
                    'type' => true, 'relation' => true, 'native_path' => true, 'first_year' => true,
                    'fields' => ['*' => true], 'match' => true, 'label' => true, 'labels' => ['*' => true],
                ]],
                'term_fields' => ['*' => true],
                'related_term_fields' => ['*' => true],
                'suggest_subtitle' => true,
            ],
            'conditions' => ['*' => ['attribute' => true, 'operator' => true, 'value' => true, 'filterable' => true]],
            'referenced_by' => ['*' => true],
            'optional' => true,
            'seo' => ['title' => true, 'description' => true, 'image' => true, 'author' => true],
            'views' => ['item' => true, 'index' => true],
            'decorator' => true,
            'routes' => ['*' => true],
            'localization' => true,
        ];

        return [
            'connect_timeout' => true,
            'timeout' => true,
            'retries' => true,
            'retry_delay_ms' => true,
            'cache' => ['enabled' => true, 'fresh' => true, 'stale' => true, 'negative' => true, 'store' => true],
            'related' => ['max_requests' => true],
            'schema_version' => true,
            'localization' => ['enabled' => true, 'languages' => true, 'default_language' => true],
            'sources' => ['*' => $source],
            'default_source' => true,
            'destinations' => ['*' => $destination],
            'content_types' => ['*' => $type],
            'search' => [
                'enabled' => true,
                'tabs' => true,
                'per_page' => true,
                'native_limit' => true,
                'cache' => true,
                'suggestions' => ['limit' => true, 'quotas' => ['*' => true]],
                'term' => ['min' => true, 'max' => true, 'max_words' => true],
            ],
            'routes' => ['auto' => true, 'prefix' => true, 'middleware' => true, 'alias_pattern' => true],
            'cache_flush_webhook' => ['path' => true, 'tolerance' => true],
            'limits' => ['content' => true, 'search_suggest' => true, 'cache_flush_webhook' => true],
        ];
    }

    /**
     * @param  array<string, mixed>  $config  The `drupal` config.
     * @return list<string> One message per key the schema does not know.
     */
    public static function unknownKeys(array $config): array
    {
        $problems = [];

        self::walk(self::tree(), $config, '', $problems);

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<string>  $problems
     */
    private static function walk(array $node, mixed $value, string $at, array &$problems): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $child) {
            $path = $at === '' ? (string) $key : "$at.$key";
            $next = $node[$key] ?? $node['*'] ?? null;

            if ($next === null) {
                $problems[] = "$path: unknown key".self::suggestion((string) $key, $node);

                continue;
            }

            if (is_array($next)) {
                self::walk($next, $child, $path, $problems);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private static function suggestion(string $key, array $node): string
    {
        $best = null;
        $distance = 3;

        foreach (array_keys($node) as $known) {
            $d = levenshtein($key, (string) $known);

            if ($d < $distance) {
                [$best, $distance] = [$known, $d];
            }
        }

        return $best === null ? '.' : "; did you mean [$best]?";
    }
}
