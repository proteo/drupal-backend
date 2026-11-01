# Changelog

All notable changes to this package are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package follows [Semantic Versioning](https://semver.org/).

## 2.0.0 - 2026-10-30

### Added

- `drupal:scaffold-content-entities {type?*}` creates a starter Entity class for each declared content type (or the named ones) that has none, and never overwrites one. It writes `title()`, `plain{Field}()` for excerpts and a `F j, Y` method for dates, and leaves relation and boolean methods commented out.
- A content type can serve items that have no path alias at their system path: declare `fields.nid` on a node type or `fields.tid` on a term type, pointing at the attribute holding Drupal's internal id (`'nid' => ['source' => 'drupal_internal__nid']`). Such items link to `/{url_prefix}/node/{nid}` or `/{url_prefix}/taxonomy/term/{tid}`, and a system-path request for an item that has since gained an alias is redirected to it with a 301. Item routes accept the system path of their type whatever `routes.alias_pattern` allows. Drupal must expose the attribute.
- `drupal:contract` lists each node and term type's path attribute, its internal id attribute when declared, and otherwise what happens to items without an alias.
- `drupal:validate` adds `Path` and `Internal id` checks on each node and term type's sample item. It fails when the path attribute is absent or malformed, when a declared `nid`/`tid` is absent or not a positive integer, and when the sample has no alias and the type declares neither.

### Changed

- **Breaking:** one config file, `config/drupal.php`. The request and cache settings (`connect_timeout`, `timeout`, `retries`, `retry_delay_ms`, `cache`, `related`) now sit beside `schema_version`, `sources`, `content_types`, `search`, `routes`, `webhook` and `limits`. Only those settings are merged as defaults; the sample sources and content types are published, never merged.
- **Breaking:** `config/drupal-backend.php` is no longer read. While `config('drupal-backend')` exists the application refuses to boot; merge its keys into `config/drupal.php` and delete it.
- **Breaking:** the content type `entity` key is removed (`drupal:validate` reports it). The Entity class is found by name: `App\Content\{EntityType}\{Bundle}`, then `App\Content\{Bundle}`, then the base `Entity`. Rename project classes to fit.
- Config values are declared raw; trimming, casting, defaults and range checks live in the package, which now also rejects out-of-range timeouts, retries and cache windows, an invalid `cache.store` and a malformed `base_url` or alias pattern.
- **Breaking:** the cache-flush webhook keys are renamed: `webhook` becomes `cache_flush_webhook` (top level and per source) and the per-source `flush` becomes `flush_cache`. `limits.drupal_webhook` (the rate limit of that webhook) becomes `limits.cache_flush_webhook`. The env names in the sample config change from `WEBHOOK_*` to `CACHE_WEBHOOK_*`.
- **Breaking:** the content type key `native_collection` becomes `collection_path`: the full JSON:API resource path under `jsonapi_path`, defaulting to `{entity_type}/{bundle}` (`native_collection` defaulted to the bare bundle, which Drupal does not serve). Listings, search, suggestions, related content, filter options and item fetches all use it. Rename the key and change a value such as `'track'` to `'taxonomy_term/track'`, or drop it when it equals the default; a leftover `native_collection` fails at boot. Set it only if Drupal moves the resource (JSON:API Extras). The published config lists it for every sample type. `url_prefix` is unchanged: it is the site URL prefix.
- **Breaking:** a content type's listing and search keys move into two groups. `listing` holds `path` (was `listing_path`), `per_page` and `default_sort`; `search` holds `enabled` (was `searchable`), `title_attribute`, `sorts`, `filters`, `term_fields`, `related_term_fields` and `suggest_subtitle`. `conditions` and `includes` stay on the type, as listings and search share them. A type that is not searchable still needs `search.title_attribute` when an `equals` filter offers its entries as choices. A flat key left in place fails at boot, naming where it moved.
- **Breaking:** `schema_version` is now `2`, matching the release; a descriptor declaring `3` fails at boot.
- Routes are registered fixed paths first: Page routes, then listings, then item routes, with an empty `url_prefix` (a catch-all `/{alias}`) last. A catch-all type no longer shadows the routes of types declared after it, nor any Page route.
- Backend failures (404, 502, 503) render the package's error pages only when `APP_ENV` is `production`. In any other environment Laravel renders them itself, so developers get the debug page, and the exception message includes the upstream detail (URL, status, reason). A not found is still a 404, through Laravel's own page.
- `drupal:validate` uses the configured timeouts and lists the resolved Entity class per content type.
- **Breaking:** every node and taxonomy term type must declare where its path lives, in the reserved `fields.path` entry (`'path' => ['source' => 'path']`). There is no default, and a missing entry fails at boot. `source` is a dot path into `attributes`, so a renamed attribute works, and the attribute may hold a string alias or core's `{alias, pid, langcode}` object. `fields.path`, `fields.nid` and `fields.tid` accept only `source`, and `path` is an error on any other entity type. `nid` and `tid` can no longer name ordinary fields or relations.
- **Breaking:** only one served content type may have an empty `url_prefix`; a second one fails at boot, since its items could never be reached. Pages and references do not count. Give the extra types a `url_prefix`.
- An item without an alias, on a type that does not declare `nid`/`tid`, is a Bad response with reason `unaliased item`, naming the item and the fix. A mistyped path `source` is a Bad response too, never a fallback.
- Search suggestions read the declared path and internal id attributes. A suggestion whose path cannot be resolved is dropped and logged as a warning.
- `drupal:validate` tries Decoupled Router with the sample's resolved alias or system path instead of `attributes.path`.
- `FakesDrupal::fakeEntity()` writes `path` under the declared source, `'path' => null` fakes an unaliased item, and `nid`/`tid` are value keys when the type declares them. `DescriptorSmokeTests` requests `$entity->url()`.
- The published config is a sample bookstore (`book`, `author`, `category`).

## 1.0.0 - 2026-10-29

### Added

Allows a Drupal site exposing nodes and taxonomies as JSON:API resources to be used as a content backend for a Laravel app. You can create listings of nodes and a search page with Livewire-powered pagination.
