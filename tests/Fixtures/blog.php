<?php

/*
 * Wildcard fixture: nodes served under wildcard segments, and every kind of target. Names are examples;
 * nothing in the package may depend on them.
 */

return [
    'schema_version' => 2,

    'sources' => [
        'default' => ['base_url' => 'https://blog.test'],
        'archive' => ['base_url' => 'https://archive.test'],
    ],

    'content_types' => [
        // One wildcard before the alias.
        'post' => [
            'entity_type' => 'node',
            'bundle' => 'post',
            'path_structure' => '{topic}/{alias}',
            'alias_prefix' => '',
            'fields' => [
                'path' => ['source' => 'path'],
                'title' => ['source' => 'title', 'required' => true],
            ],
        ],

        // Literals around two wildcards.
        'guide' => [
            'entity_type' => 'node',
            'bundle' => 'guide',
            'path_structure' => 'guide/{topic}/{series}/{alias}',
            'alias_prefix' => 'guides',
            'fields' => [
                'path' => ['source' => 'path'],
                'title' => ['source' => 'title', 'required' => true],
            ],
        ],

        // A wildcard whose target lives on a second Source.
        'report' => [
            'entity_type' => 'node',
            'bundle' => 'report',
            'path_structure' => 'reports/{partner}/{alias}',
            'alias_prefix' => 'reports',
            'fields' => [
                'path' => ['source' => 'path'],
                'title' => ['source' => 'title', 'required' => true],
            ],
        ],

        // Taxonomy target.
        'topic' => [
            'entity_type' => 'taxonomy_term',
            'bundle' => 'topic',
            'alias_prefix' => 'topics',
            'search' => ['title_attribute' => 'name'],
            'fields' => [
                'path' => ['source' => 'path'],
                'name' => ['source' => 'name', 'required' => true],
            ],
        ],

        // Node target.
        'series' => [
            'entity_type' => 'node',
            'bundle' => 'series',
            'path_structure' => 'series/{alias}',
            'alias_prefix' => 'series',
            'fields' => [
                'path' => ['source' => 'path'],
                'title' => ['source' => 'title', 'required' => true],
            ],
        ],

        // Target on another Source.
        'partner' => [
            'source' => 'archive',
            'entity_type' => 'taxonomy_term',
            'bundle' => 'partner',
            'alias_prefix' => 'partners',
            'search' => ['title_attribute' => 'name'],
            'fields' => [
                'path' => ['source' => 'path'],
                'name' => ['source' => 'name', 'required' => true],
            ],
        ],
    ],
];
