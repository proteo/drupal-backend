<?php

use Proteo\DrupalBackend\Tests\Fixtures\TalkDecorator;

/*
 * Parity fixture: a conference site. Two searchable Primaries, one that is not
 * searchable, term, media and paragraph Facets, and a second Source.
 */

return [
    'schema_version' => 2,

    // #region sources
    'sources' => [
        'default' => [
            'base_url' => 'https://drupal.test',
            'jsonapi_path' => '/jsonapi',
            'files_path' => '/sites/default/files',
            'cache_flush_webhook' => ['secret' => 'shared-secret', 'tolerance' => 30],
        ],
        'reviews' => [
            'base_url' => 'https://reviews.test',
            'jsonapi_path' => '/api',
            'frontend_url' => 'https://reviews.example',
        ],
    ],
    // #endregion sources

    'content_types' => [
        // #region talk
        'talk' => [
            'entity_type' => 'node',
            'bundle' => 'talk',
            'path_structure' => 'talk/{alias}',
            'alias_prefix' => '',
            'listing' => [
                'path' => '/talks',
                'per_page' => 15,
                'default_sort' => '-created',
            ],
            'decorator' => TalkDecorator::class,
            'fields' => [
                'path' => ['source' => 'path'],
                'title' => ['source' => 'title', 'required' => true],
                'date' => ['source' => 'created', 'type' => 'date'],
                'teaser' => ['source' => 'short_description', 'type' => 'html'],
                'content' => ['source' => 'description', 'type' => 'html'],
                'review_id' => ['source' => 'review_reference'],
            ],
            'relations' => [
                'speakers' => ['to' => 'speaker', 'via' => 'speaker', 'many' => true],
                'topics' => ['to' => 'topic', 'via' => 'topic', 'many' => true],
                'tracks' => ['to' => 'track', 'via' => 'tracks', 'many' => true],
                'slide_resources' => ['to' => 'resource', 'via' => 'slides_resources', 'many' => true],
                'recording_resources' => ['to' => 'resource', 'via' => 'recording_resources', 'many' => true],
                'deck' => ['to' => 'slides', 'via' => 'deck', 'optional' => true],
                'cover' => ['type' => 'image', 'via' => 'cover', 'image_field' => 'field_media_image'],
            ],
            'includes' => [
                'item' => ['speakers', 'topics', 'tracks', 'slide_resources', 'recording_resources', 'cover'],
                'listing' => ['cover', 'speakers', 'topics', 'slide_resources', 'recording_resources'],
            ],
            'search' => [
                'filters' => [
                    'topic' => ['type' => 'equals', 'relation' => 'topics', 'native_path' => 'topic.id'],
                    'speaker' => ['type' => 'equals', 'relation' => 'speakers', 'native_path' => 'speaker.id'],
                    'track' => ['type' => 'equals', 'relation' => 'tracks', 'native_path' => 'tracks.id'],
                    'year' => ['type' => 'year_range', 'native_path' => 'created', 'first_year' => 2021],
                    'materials' => ['type' => 'boolean', 'fields' => ['slides' => ['native' => 'has_slides'], 'recording' => ['native' => 'has_recording']], 'match' => 'any'],
                ],
                'sorts' => ['newest' => '-created', 'oldest' => 'created', 'title' => 'title'],
                'suggest_subtitle' => 'speakers',
                'term_fields' => ['title' => 5, 'description.value' => 1],
                'related_term_fields' => ['speaker.title' => 3, 'topic.name' => 2, 'tracks.name' => 2],
            ],
            'seo' => ['title' => 'title', 'description' => ['field' => 'teaser', 'max' => 160], 'image' => 'cover', 'author' => 'speakers'],
        ],
        // #endregion talk

        // A second searchable Primary: its own filter and sort.
        'workshop' => [
            'entity_type' => 'node',
            'bundle' => 'workshop',
            'path_structure' => 'workshop/{alias}',
            'alias_prefix' => '',
            'listing' => [
                'path' => '/workshops',
            ],
            'fields' => [
                'path' => ['source' => 'path'],
                'title' => ['source' => 'title', 'required' => true],
                'level' => ['source' => 'level'],
            ],
            'search' => [
                'title_attribute' => 'title',
                'filters' => [
                    'level' => ['type' => 'equals', 'relation' => 'levels', 'native_path' => 'level.id'],
                ],
                'sorts' => ['soonest' => 'start'],
                'term_fields' => ['title' => 5],
            ],
            'relations' => ['levels' => ['to' => 'topic', 'via' => 'level', 'many' => true]],
        ],

        // #region speaker
        // A Primary that is not searchable keeps its routes, listing and item pages.
        'speaker' => [
            'entity_type' => 'node',
            'bundle' => 'speaker',
            'path_structure' => 'speaker/{alias}',
            'alias_prefix' => '',
            'search' => [
                'enabled' => false,
                'title_attribute' => 'title',
            ],
            'listing' => [
                'path' => '/speakers',
                'per_page' => 20,
                'default_sort' => 'title',
            ],
            'conditions' => [['attribute' => 'talk_count', 'operator' => '>', 'value' => 0]],
            'fields' => [
                'path' => ['source' => 'path'],
                'name' => ['source' => 'title', 'required' => true],
                'bio' => ['source' => 'bio', 'type' => 'html'],
                'talk_count' => ['source' => 'talk_count', 'type' => 'integer'],
            ],
        ],
        // #endregion speaker

        'topic' => [
            'entity_type' => 'taxonomy_term',
            'bundle' => 'topic',
            'search' => [
                'enabled' => true,
                'title_attribute' => 'name',
            ],
            'listing' => [
                'path' => '/topics',
                'per_page' => 20,
                'default_sort' => 'name',
            ],
            'conditions' => [['attribute' => 'talk_count', 'operator' => '>', 'value' => 0]],
            'fields' => [
                'path' => ['source' => 'path'],
                'name' => ['source' => 'name', 'required' => true],
                'talk_count' => ['source' => 'talk_count', 'type' => 'integer'],
            ],
        ],

        // The native collection differs from the default {entity_type}/{bundle}.
        'track' => [
            'entity_type' => 'taxonomy_term',
            'bundle' => 'tracks',
            'collection_path' => 'taxonomy_term/track',
            'search' => [
                'enabled' => true,
                'title_attribute' => 'name',
            ],
            'conditions' => [['attribute' => 'talk_count', 'operator' => '>', 'value' => 0]],
            'fields' => [
                'path' => ['source' => 'path'],
                'name' => ['source' => 'name', 'required' => true],
                'talk_count' => ['source' => 'talk_count', 'type' => 'integer'],
            ],
        ],

        // Media: no alias, no routes. The `file` relation yields the downloadable file.
        'slides' => [
            'entity_type' => 'media',
            'bundle' => 'slides',
            'fields' => [
                'name' => ['source' => 'name', 'required' => true],
            ],
            'relations' => [
                'file' => ['type' => 'file', 'via' => 'field_media_file'],
            ],
            'includes' => ['item' => ['file']],
        ],

        // A paragraph has no path alias, so it has no path and no routes.
        'resource' => [
            'entity_type' => 'paragraph',
            'bundle' => 'resource',
            'fields' => [
                'href' => ['source' => 'url', 'required' => true],
            ],
        ],

        'page' => [
            'role' => 'page',
            'entity_type' => 'node',
            'bundle' => 'page',
            'path_structure' => '{alias}',
            'alias_prefix' => '',
            'fields' => [
                'path' => ['source' => 'path'],
                'title' => ['source' => 'title', 'required' => true],
                'body' => ['source' => 'body', 'type' => 'html'],
            ],
            'relations' => ['image' => ['type' => 'image', 'via' => 'image']],
            'routes' => ['about' => '/about'],
        ],

        // #region review
        'review' => [
            'role' => 'reference',
            'source' => 'reviews',
            'entity_type' => 'node',
            'bundle' => 'article',
            'collection_path' => 'node/article',
            'referenced_by' => ['talk' => 'review_id'],
            'fields' => [
                'path' => ['source' => 'path'],
                'title' => ['source' => 'title', 'required' => true],
                'teaser' => ['source' => 'teaser', 'type' => 'excerpt', 'length' => 300],
            ],
        ],
        // #endregion review
    ],

    // #region search
    'search' => [
        'enabled' => true,
        'tabs' => ['talk', 'workshop', 'topic', 'track'],
        'suggestions' => ['limit' => 10, 'quotas' => ['talk' => 5, 'workshop' => 2, 'topic' => 1, 'track' => 2]],
    ],
    // #endregion search
];
