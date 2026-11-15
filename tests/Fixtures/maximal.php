<?php

/*
 * Every key of the schema, set to a value other than its default, on top of the conference fixture.
 * SchemaDriftTest holds the schema and the factory to it: a key listed in the schema must appear here,
 * and each key here must change what the factory builds.
 */

$config = require __DIR__.'/conference.php';

$config = array_replace_recursive($config, [
    'default_source' => 'default',
    'connect_timeout' => 4,
    'timeout' => 20,
    'retries' => 3,
    'retry_delay_ms' => 150,
    'cache' => ['enabled' => false, 'fresh' => 120, 'stale' => 3600, 'negative' => 30, 'store' => 'array'],
    'related' => ['max_requests' => 6],
    'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],

    'sources' => [
        'default' => [
            'jsonapi_path' => '/drupal/jsonapi',
            'frontend_url' => 'https://drupal.example',
            'flush_cache' => ['also' => ['sources' => ['reviews']]],
            'timeout' => 7,
            'connect_timeout' => 3,
            'retries' => 1,
            'retry_delay_ms' => 90,
            'localization' => ['languages' => ['en', 'es'], 'default_language' => 'es'],
        ],
    ],

    'destinations' => [
        'submissions' => [
            'source' => 'default',
            'auth' => ['type' => 'basic', 'username' => 'uploader', 'password' => 'secret'],
            'localization' => ['languages' => ['es']],
        ],
        'standalone' => [
            'base_url' => 'https://uploads.test',
            'jsonapi_path' => '/up/jsonapi',
            'timeout' => 30,
            'connect_timeout' => 5,
            'auth' => ['username' => 'other', 'password' => 'secret'],
        ],
    ],

    'content_types' => [
        'talk' => [
            'localization' => true,
            'path_structure' => 'talks/{alias}',
            'views' => ['item' => 'talks.show', 'index' => 'talks.list'],
            'search' => [
                'filters' => [
                    'track' => ['labels' => ['1' => 'Keynotes']],
                    'year' => ['label' => 'Year of the talk'],
                    'materials' => ['match' => 'all'],
                ],
            ],
        ],
        'workshop' => ['path_structure' => 'workshops/{alias}'],
        'speaker' => ['path_structure' => 'speakers/{alias}', 'conditions' => [['value' => 1]]],
        'topic' => ['conditions' => [['value' => 1, 'filterable' => true]]],
        'track' => ['conditions' => [['value' => 1]]],
        'slides' => ['optional' => true],
        'review' => ['collection_path' => 'node/review'],
    ],

    'search' => [
        'tabs' => ['workshop', 'talk', 'topic', 'track'],
        'per_page' => 12,
        'native_limit' => 40,
        'cache' => 30,
        'suggestions' => ['limit' => 8],
        'term' => ['min' => 3, 'max' => 80, 'max_words' => 8],
    ],

    'routes' => ['auto' => false, 'prefix' => 'conf', 'middleware' => ['web', 'throttle:60'], 'alias_pattern' => '[a-z0-9-]{1,64}'],
    'cache_flush_webhook' => ['path' => '/hooks/flush', 'tolerance' => 45],
    'limits' => ['content' => 100, 'search_suggest' => 30, 'cache_flush_webhook' => 20],
]);

return $config;
