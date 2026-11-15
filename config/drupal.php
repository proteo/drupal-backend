<?php

/*
|--------------------------------------------------------------------------
| Drupal backend
|--------------------------------------------------------------------------
|
| The one configuration file of proteo/drupal-backend: how to talk to Drupal
| (top of the file) and which Drupal content the site serves (from
| `schema_version` down). Declare values raw, e.g. `env('DRUPAL_BASE_URL')`:
| the package trims, casts, defaults and validates them where it uses them.
|
| The sources and content types below are a starting point built around a
| small bookstore: books, their authors and their categories. Replace them
| with your own. With no content types the package stays inert.
|
| The package merges only the settings above `schema_version` into your copy
| of this file, so a project that publishes it replaces whole sections.
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Requests and cache
    |--------------------------------------------------------------------------
    |
    | Shared settings for talking to the Drupal JSON:API. A source can override
    | the four request settings under its own key.
    */

    // Seconds to wait for a connection and for the whole request.
    'connect_timeout' => env('DRUPAL_CONNECT_TIMEOUT', 3),
    'timeout' => env('DRUPAL_TIMEOUT', 10),

    // Extra attempts for GET requests after a connection error or 5xx, and the pause between them.
    'retries' => env('DRUPAL_RETRIES', 2),
    'retry_delay_ms' => env('DRUPAL_RETRY_DELAY_MS', 200),

    // Content cache. Set DRUPAL_CACHE_ENABLED=false in local development to always see current backend content.
    'cache' => [
        'enabled' => env('DRUPAL_CACHE_ENABLED', true),
        // Seconds an entry is served without revalidation.
        'fresh' => env('DRUPAL_CACHE_FRESH', 300),
        // Seconds past the fresh window that a stale copy is still served (also when Drupal is failing).
        'stale' => env('DRUPAL_CACHE_STALE', 86400),
        // Seconds an unknown alias is remembered as not found.
        'negative' => env('DRUPAL_CACHE_NEGATIVE', 60),
        // Dedicated cache store; null uses the default one.
        'store' => env('DRUPAL_CACHE_STORE'),
    ],

    // Related content sends one request per target type and criterion; a request over this many
    // is a configuration error.
    'related' => [
        'max_requests' => env('DRUPAL_RELATED_MAX_REQUESTS', 12),
    ],

    /*
    |--------------------------------------------------------------------------
    | Descriptor
    |--------------------------------------------------------------------------
    |
    | The Drupal content this site serves. See the package CONTEXT.md for the
    | vocabulary.
    */

    // Bumped when the descriptor format changes incompatibly; boot fails on a mismatch.
    'schema_version' => 2,

    // name => one Drupal backend. Every content type belongs to exactly one.
    'sources' => [
        'default' => [
            'base_url' => env('DRUPAL_BASE_URL'),
            'jsonapi_path' => env('DRUPAL_JSONAPI_PATH', '/jsonapi'),
            'files_path' => env('DRUPAL_FILES_PATH'),
            // Where this source's items are served when it is not this site (a Reference content type).
            'frontend_url' => env('DRUPAL_FRONTEND_URL'),
            // `tolerance` overrides `cache_flush_webhook.tolerance` below for this source; null keeps it.
            'cache_flush_webhook' => ['secret' => env('CACHE_WEBHOOK_SECRET'), 'tolerance' => null],
            // `also.sources` lists other sources whose cache is cleared along with this one, whenever this
            // source is flushed by its webhook or by `drupal:flush <source>`. It is transitive, and every name
            // must be a declared source. Use it when content here is rendered from another source, e.g.
            // ['also' => ['sources' => ['reviews']]]. `sources` is the only key `also` accepts.
            'flush_cache' => ['also' => ['sources' => []]],
            // Any of 'connect_timeout', 'timeout', 'retries' and 'retry_delay_ms' set here
            // overrides the shared value above for this source only.
        ],
    ],

    // Defaults to the source named "default", else the first one.
    'default_source' => null,

    // name => one Drupal backend this site writes to (uploads). Optional; none by default. Scaffold the
    // class that sends to one with `php artisan drupal:scaffold-destination <name>`.
    // Every upload is authenticated: create the Drupal role and user first (see `php artisan drupal:contract`).
    // Writes are never retried, so only `timeout` and `connect_timeout` can be set here.
    // 'destinations' => [
    //     'submissions' => [
    //         // Reuse the base_url and jsonapi_path of a source above ...
    //         'source' => 'default',
    //         // ... or give the destination its own (declare exactly one of the two):
    //         // 'base_url' => env('SUBMIT_BASE_URL'),
    //         // 'jsonapi_path' => '/jsonapi',
    //         'timeout' => null,
    //         'connect_timeout' => null,
    //         // Only HTTP Basic is supported. Blank values do not stop the app from booting;
    //         // using the destination fails, and `drupal:validate` reports them.
    //         'auth' => ['type' => 'basic', 'username' => env('SUBMIT_USERNAME'), 'password' => env('SUBMIT_PASSWORD')],
    //     ],
    // ],

    // App\Content\Node\Book first if that exists. With neither, the base Entity is used.
    'content_types' => [

        // A dummy book content type. It describes the correct structure for a main content type with relations to
        // other content types. Use it as a starting point to create yours.
        // - key => content type, as you want Laravel to handle it. It represents one Drupal (entity type, bundle) pair.
        // - Using the `book` example, an Entity class is looked using the name: App\Content\Book for node/book.
        'book' => [
            // Drupal entity and bundle.
            'entity_type' => 'node',
            'bundle' => 'book',
            // JSON:API resource path under `jsonapi_path`, used for every Drupal request. Defaults to
            // {entity_type}/{bundle}; change it only if Drupal moves the resource (e.g. "JSON:API Extras").
            'collection_path' => 'node/book',
            // This site's side: how items are served, as `/`-separated segments ending in `{alias}`. Defaults to
            // `{content type key}/{alias}`.
            // - `{alias}` is required and always last: it identifies the item.
            // - Plain segments (`book/{alias}`) are literals of the public URL; Drupal never sees them. `{alias}` alone
            //   registers a catch-all route, matched after every other route; two types can't share the same shape.
            // - A segment named after another content type's key (`{category}/{alias}`) is a wildcard segment: its value is
            //   part of the Drupal path alias, and that resource is loaded with the item (the whole request is a 404 if it
            //   can't be) and read on the entity and in the view as `$category`. Wildcards come before `{alias}`, are only
            //   for `node` types with aliased paths, and the paths in Drupal must be configured to match.
            // - On a localized type it may be a map of language to structure, to translate the literal segments
            //   (`['en' => 'book/{alias}', 'es' => 'libro/{alias}']`). Only literal text may differ, the map includes the
            //   site's default language, and a language left out uses the default's. The old form (`/es/book/...`) is then
            //   a 404. Independent of `alias_prefix`; set both.
            'path_structure' => 'book/{alias}',
            // Drupal side: prepended to {alias} to build the Drupal path alias to look up, and stripped from links.
            // Defaults to the content type key;
            'alias_prefix' => '',
            // frontend name => Drupal field.
            'fields' => [
                // Required on node and taxonomy term types: the Drupal attribute holding the path alias (a string,
                // or core's {alias, pid, langcode} object). No default.
                'path' => ['source' => 'path'],
                // Optional: 'nid' => ['source' => 'drupal_internal__nid'] (or 'tid' on term types) serves items that
                // have no alias at their system path, e.g. /book/node/84. Drupal must expose that attribute.
                'title' => ['source' => 'field_title', 'required' => true],
                'date' => ['source' => 'created', 'type' => 'date'],
                'teaser' => ['source' => 'field_short_description', 'type' => 'html'],
                'content' => ['source' => 'field_body', 'type' => 'html'],
            ],
            // Data described in the `includes` JSON:API resource response that must fetched along.
            'includes' => [
                // Includes to be loaded when displaying the item's page.
                'item' => ['authors', 'categories'],
                // Includes to be loaded for each listing row.
                'listing' => ['authors', 'categories'],
            ],
            // A book points at other content types with relations: `to` names the content type,
            // `via` the Drupal relationship field that holds the reference.
            'relations' => [
                'authors' => ['to' => 'author', 'via' => 'field_author', 'many' => true],
                'categories' => ['to' => 'category', 'via' => 'field_category', 'many' => true],
                'cover_image' => ['type' => 'image', 'via' => 'field_cover', 'image_field' => 'field_media_image'],
            ],
            // The listing page: its URL, how many items per page and their order (a JSON:API sort, `-` descending).
            'listing' => [
                'path' => '/books',
                'per_page' => 15,
                'default_sort' => '-created',
            ],
            // How this type behaves as a tab of the search page. Nodes are searchable by default, unless `enabled` is
            // explicitely set to false; any other entity type is searchable only when it is explicitely set to true.
            'search' => [
                // 'enabled' => false,
                // URL parameter => filter offered on this type's tab.
                'filters' => [
                    'category' => [
                        'type' => 'equals', 'relation' => 'categories', 'native_path' => 'field_category.id',
                    ],
                    'author' => [
                        'type' => 'equals', 'relation' => 'authors', 'native_path' => 'field_author.id',
                    ],
                    'year' => [
                        'type' => 'year_range', 'native_path' => 'created', 'first_year' => 2021,
                        'label' => 'Year of publication',
                    ],
                ],
                // The Drupal attribute holding an item's display name (`title` on nodes, `name` on terms), not a
                // frontend field name. Used in suggestions and the "Title" order.
                'title_attribute' => 'title',
                // The relation whose first entry's name is shown beside a search suggestion.
                'suggest_subtitle' => 'authors',
                // Orders offered beside relevance: name => JSON:API sort.
                'sorts' => ['newest' => '-created', 'oldest' => 'created', 'title' => 'title'],
                // Relevance, as Drupal attribute path => weight. Used only while the top-level `search.enabled` is
                // on; Drupal must allow `CONTAINS` filtering on every path listed here.
                // - `term_fields`: this item's own attributes. Each typed word found in one adds that field's weight,
                //   so a word in the title outranks one in the description. Defaults to the title attribute with weight 1.
                // - `related_term_fields`: `{via}.{attribute}` paths through a relation. Each one is an extra request
                //   to Drupal, and its weight is added once to every item it matched, e.g. a book whose author's name
                //   matches. Defaults to none.
                // Run `php artisan drupal:contract` to list the filters Drupal must allow, and `drupal:validate` to
                // check them against a live backend.
                'term_fields' => ['field_title' => 5, 'field_short_description.value' => 1],
                'related_term_fields' => ['field_author.title' => 3, 'field_category.name' => 2],
            ],
        ],

        // Referenced by the book's `authors` relation; a content type of its own so it has pages too.
        'author' => [
            'entity_type' => 'node',
            'bundle' => 'author',
            'collection_path' => 'node/author',
            'fields' => [
                'path' => ['source' => 'path'],
                'name' => ['source' => 'title', 'required' => true],
                'bio' => ['source' => 'bio', 'type' => 'html'],
                // Example of a computed field that counts the number of books assigned to this author on the Drupal
                // side, and arrives in the JSON:API resource payload.
                'book_count' => ['source' => 'book_count', 'type' => 'integer'],
            ],
            'listing' => [
                'path' => '/authors',
                'per_page' => 20,
                'default_sort' => 'title',
            ],
            'search' => [
                'title_attribute' => 'title',
            ],
            // Hides authors without books from lists, search and suggestions (not from their own page).
            'conditions' => [['attribute' => 'book_count', 'operator' => '>', 'value' => 0]],
        ],

        // A vocabulary is a taxonomy_term bundle, referenced by the book's `categories` relation.
        'category' => [
            'entity_type' => 'taxonomy_term',
            'bundle' => 'category',
            'collection_path' => 'taxonomy_term/category',
            'fields' => [
                'path' => ['source' => 'path'],
                'name' => ['source' => 'name', 'required' => true],
                'description' => ['source' => 'description', 'type' => 'html'],
                'book_count' => ['source' => 'book_count', 'type' => 'integer'],
            ],
            'listing' => [
                'path' => '/categories',
                'per_page' => 20,
                'default_sort' => 'name',
            ],
            // A taxonomy term is searchable only when enabled.
            'search' => [
                'enabled' => true,
                'title_attribute' => 'name',
            ],
            'conditions' => [['attribute' => 'book_count', 'operator' => '>', 'value' => 0]],
        ],
    ],

    'search' => [
        'enabled' => true,
        // The tabs of the search page, in order; the first is the default.
        'tabs' => ['book', 'author', 'category'],
        'per_page' => 18,
        // Matches a native collection request returns at most.
        'native_limit' => 50,
        // Seconds a search result is served without refetching. No stale window; 0 disables search caching.
        'cache' => env('DRUPAL_CACHE_SEARCH', 60),
        // The quotas keep a type with many matches from crowding out the rest.
        'suggestions' => ['limit' => 10, 'quotas' => ['book' => 5, 'author' => 2, 'category' => 1]],
        // What a typed term may look like before it is searched.
        'term' => ['min' => 2, 'max' => 100, 'max_words' => 10],
    ],

    // Serve content in several languages (optional; leave out for a monolingual site). The default language
    // has no URL prefix, the others are served under their code (/es/..., /pt-br/...). A language is one
    // lowercase code: it is the Drupal langcode, the URL prefix and the hreflang. Per-type, per-Source and
    // per-Destination keys are described in the Localization guide:
    //   'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
    //   sources.{name}.localization:  ['languages' => ['en', 'es']] or false (monolingual)
    //   content_types.{key}.localization:  true
    //   destinations.{name}.localization:  ['languages' => ['en', 'es']]
    // A Page's `routes` entry may also be a map: 'about' => ['en' => '/about', 'es' => '/acerca-de'].

    // The item and listing pages of the content types above. With `auto` on, the package registers them
    // all itself. Turn it off to register them where you want, in routes/web.php:
    //   Route::drupalContent('book', 'author', 'category');
    // The search and cache-flush webhook routes are always registered. The other keys apply to both ways.
    'routes' => [
        'auto' => true,
        'prefix' => '',
        'middleware' => ['web'],
        // Regular expression the {alias} segment of every item URL (see `path_structure`) must match, for all
        // content types. A URL that doesn't match is a 404 before any request to Drupal. Don't add ^ or $, and
        // don't allow "/" so an alias stays one segment. Loosen it only if your Drupal aliases use other
        // characters, e.g. '[A-Za-z0-9._-]{1,128}'; `\/` is only for a final `{alias}` spanning several segments.
        // Listing, page and search routes are not affected.
        'alias_pattern' => '[a-z0-9-]{1,128}',
    ],

    // Where Drupal signals a change, so the cache for that source is flushed.
    'cache_flush_webhook' => [
        'path' => '/hooks/drupal',
        // Seconds a signed timestamp stays valid; a source may override it.
        'tolerance' => env('CACHE_WEBHOOK_TOLERANCE', 30),
    ],

    // Requests per minute and client.
    'limits' => [
        'content' => env('CONTENT_RATE_LIMIT', 120),
        'search_suggest' => 60,
        'cache_flush_webhook' => 60,
    ],

];
