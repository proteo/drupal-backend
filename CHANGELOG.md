# Changelog

All notable changes to this package are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package follows [Semantic Versioning](https://semver.org/).

## 2.0.0 - 2026-10-30

### Changed

- **Breaking:** one config file, `config/drupal.php`. The request and cache settings (`connect_timeout`, `timeout`, `retries`, `retry_delay_ms`, `cache`, `related`) now sit beside `schema_version`, `sources`, `content_types`, `search`, `routes`, `webhook` and `limits`. Only those settings are merged as defaults; the sample sources and content types are published, never merged.
- **Breaking:** `config/drupal-backend.php` is no longer read. While `config('drupal-backend')` exists the application refuses to boot; merge its keys into `config/drupal.php` and delete it.
- **Breaking:** the content type `entity` key is removed (`drupal:validate` reports it). The Entity class is found by name: `App\Content\{EntityType}\{Bundle}`, then `App\Content\{Bundle}`, then the base `Entity`. Rename project classes to fit.
- Config values are declared raw; trimming, casting, defaults and range checks live in the package, which now also rejects out-of-range timeouts, retries and cache windows, an invalid `cache.store` and a malformed `base_url` or alias pattern.
- `drupal:validate` uses the configured timeouts and lists the resolved Entity class per content type.
- The published config is a sample bookstore (`book`, `author`, `category`).

## 1.0.0 - 2026-10-29

### Added

Allows a Drupal site exposing nodes and taxonomies as JSON:API resources to be used as a content backend for a Laravel app. You can create listings of nodes and a search page with Livewire-powered pagination.
