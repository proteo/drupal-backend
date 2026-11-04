<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * Descriptor keys that earlier schema versions had and later ones removed, with
 * what replaces each. An older descriptor fails at boot with every one it still
 * uses, and a current one fails on the same list if it keeps them.
 *
 * One entry per removed key: where it sat and what replaces it. Adding a key is that one entry.
 */
final class RemovedKeys
{
    /** A key of a content type. */
    private const string TYPE = 'type';

    /** A key of the top-level `search` map. */
    private const string SEARCH = 'search';

    /** A map of keys under the top-level `search` map. */
    private const string SEARCH_MAP = 'search_map';

    /** Something inside a filter: its `type` value, a key, or the entries of its `fields`. */
    private const string FILTER = 'filter';

    /** Something inside a condition. */
    private const string CONDITION = 'condition';

    /** Something inside a relation: its `type` value. */
    private const string RELATION = 'relation';

    private const string EXTENSION = 'the `proteo/drupal-search-api` package';

    /** @var array<string, array{string, string}> Name => [where it sat, replacement] */
    private const array REMOVED = [
        'facet_of' => [self::TYPE, 'drop it: a Facet is any non-node entity type and is not tied to one Primary; relate the types with a relation and an `equals` filter'],
        'count_field' => [self::TYPE, 'declare the count as an ordinary field and hide empty entries with a `conditions` rule'],
        'any_flag' => [self::FILTER, 'use a `boolean` filter with `fields` and `match` (replaces `flags` and `group`)'],
        'link' => [self::RELATION, 'model the related entity as a content type and reach it with a `content` relation'],
        'search.index' => [self::SEARCH_MAP, 'move it to `index.*` in `config/drupal-search-api.php` ('.self::EXTENSION.')'],
        'search.index_lookup_pages' => [self::SEARCH, 'move it to `index.lookup_pages` in `config/drupal-search-api.php` ('.self::EXTENSION.')'],
        'search.match_strategy' => [self::SEARCH, 'move it to `index.match_strategy` in `config/drupal-search-api.php` ('.self::EXTENSION.'); core matches terms natively'],
        'match_strategy' => [self::TYPE, 'move it to `content_types.<key>.match_strategy` in `config/drupal-search-api.php` ('.self::EXTENSION.')'],
        'index_bundle' => [self::TYPE, 'move it to `content_types.<key>.bundle` in `config/drupal-search-api.php` ('.self::EXTENSION.')'],
        'index_fields' => [self::TYPE, 'name the columns directly under `filters` in `config/drupal-search-api.php` ('.self::EXTENSION.')'],
        'index_field' => [self::FILTER, 'give the filter a `native_path`; the index column goes under `filters.<key>` in `config/drupal-search-api.php` ('.self::EXTENSION.')'],
        'boolean.index' => [self::FILTER, 'keep `native` only; the index column goes under `filters.<key>.<parameter>` in `config/drupal-search-api.php` ('.self::EXTENSION.')'],
        'condition.index' => [self::CONDITION, 'drop it; the index column goes under `conditions.<attribute>` in `config/drupal-search-api.php` ('.self::EXTENSION.')'],
        'index_title_field' => [self::TYPE, 'rename it `search.title_attribute`'],
        'entity' => [self::TYPE, 'drop it: the Entity class is found by name from `entity_type` and `bundle`, e.g. `App\\Content\\Book` for `node/book`'],
        'native_collection' => [self::TYPE, 'rename it `collection_path` and give the full path under `jsonapi_path`, e.g. `taxonomy_term/track` for `track`; drop it when that is `{entity_type}/{bundle}`'],
        'url_prefix' => [self::TYPE, 'rename it `path_structure` and end it with `{alias}`: `\'talk\'` becomes `\'talk/{alias}\'`, an empty one becomes `\'{alias}\'`'],
        'related' => [self::TYPE, 'drop it and pass `:criteria`, `:types`, `:limit` and `:order` to `<x-drupal::related>`, or build a `RelatedRequest` at the call site'],
        'listing_path' => [self::TYPE, 'move it to `listing.path`'],
        'per_page' => [self::TYPE, 'move it to `listing.per_page`'],
        'default_sort' => [self::TYPE, 'move it to `listing.default_sort`'],
        'searchable' => [self::TYPE, 'move it to `search.enabled`'],
        'title_attribute' => [self::TYPE, 'move it to `search.title_attribute`'],
        'sorts' => [self::TYPE, 'move it to `search.sorts`'],
        'filters' => [self::TYPE, 'move it to `search.filters`'],
        'term_fields' => [self::TYPE, 'move it to `search.term_fields`'],
        'related_term_fields' => [self::TYPE, 'move it to `search.related_term_fields`'],
        'suggest_subtitle' => [self::TYPE, 'move it to `search.suggest_subtitle`'],
    ];

    /**
     * @param  array<string, mixed>  $config  The `drupal` config.
     * @return list<string> One line per removed key in use, naming its path.
     */
    public static function in(array $config): array
    {
        $found = [];
        $report = function (string $name, string $path) use (&$found): void {
            $found[] = "$path: ".self::REMOVED[$name][1];
        };

        $search = $config['search'] ?? null;

        if (is_array($search)) {
            foreach (self::named(self::SEARCH) as $name) {
                $key = substr($name, strlen('search.'));

                if (array_key_exists($key, $search)) {
                    $report($name, "search.$key");
                }
            }

            foreach (self::named(self::SEARCH_MAP) as $name) {
                foreach (array_keys((array) ($search[substr($name, strlen('search.'))] ?? [])) as $key) {
                    $report($name, "$name.$key");
                }
            }
        }

        foreach ((array) ($config['content_types'] ?? []) as $key => $type) {
            if (! is_array($type)) {
                continue;
            }

            foreach (self::named(self::TYPE) as $name) {
                if (array_key_exists($name, $type)) {
                    $report($name, "content_types.$key.$name");
                }
            }

            // Filters sat on the type itself before they moved under `search`.
            $filterSets = ['filters' => $type['filters'] ?? [], 'search.filters' => is_array($type['search'] ?? null) ? ($type['search']['filters'] ?? []) : []];

            foreach ($filterSets as $at => $filters) {
                foreach ((array) $filters as $name => $filter) {
                    if (! is_array($filter)) {
                        continue;
                    }

                    if (($filter['type'] ?? null) === 'any_flag') {
                        $report('any_flag', "content_types.$key.$at.$name.type");
                    }

                    if (array_key_exists('index_field', $filter)) {
                        $report('index_field', "content_types.$key.$at.$name.index_field");
                    }

                    foreach ((array) ($filter['fields'] ?? []) as $parameter => $field) {
                        // Earlier descriptors also accepted a bare string: the index column.
                        if (is_string($field) || (is_array($field) && array_key_exists('index', $field))) {
                            $report('boolean.index', "content_types.$key.$at.$name.fields.$parameter".(is_string($field) ? '' : '.index'));
                        }
                    }
                }
            }

            foreach ((array) ($type['conditions'] ?? []) as $position => $condition) {
                if (is_array($condition) && array_key_exists('index', $condition)) {
                    $report('condition.index', "content_types.$key.conditions.$position.index");
                }
            }

            foreach ((array) ($type['relations'] ?? []) as $name => $relation) {
                if (is_array($relation) && ($relation['type'] ?? null) === 'link') {
                    $report('link', "content_types.$key.relations.$name.type");
                }
            }
        }

        return $found;
    }

    /**
     * The removed keys that sat in one place, in table order.
     *
     * @return list<string>
     */
    private static function named(string $where): array
    {
        return array_keys(array_filter(self::REMOVED, fn (array $entry): bool => $entry[0] === $where));
    }
}
