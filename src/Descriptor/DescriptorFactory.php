<?php

namespace Proteo\DrupalBackend\Descriptor;

use BackedEnum;

/**
 * Turns the descriptor array into typed objects and applies the code defaults.
 *
 * Only shape errors are raised here (missing keys, unknown enum values, wrong
 * types); whether the pieces fit together is the validator's job.
 */
class DescriptorFactory
{
    /**
     * @param  array<string, mixed>  $config
     *
     * @throws InvalidDescriptor
     */
    public function make(array $config): Descriptor
    {
        $version = $config['schema_version'] ?? null;

        if ($version !== Descriptor::SCHEMA_VERSION) {
            $removed = $version === 1 ? RemovedKeys::in($config) : [];

            throw $removed === [] ? InvalidDescriptor::schemaMismatch($version) : InvalidDescriptor::removedKeys($removed);
        }

        if (($removed = RemovedKeys::in($config)) !== []) {
            throw InvalidDescriptor::removedKeys($removed);
        }

        $site = $this->localization($config['localization'] ?? null, 'localization');

        $sources = [];
        foreach ($this->map($config, 'sources') as $name => $source) {
            $sources[(string) $name] = $this->source((string) $name, $this->array($source, "sources.$name"), $site);
        }

        $destinations = [];
        foreach ($this->map($config, 'destinations') as $name => $destination) {
            $destinations[(string) $name] = $this->destination((string) $name, $this->array($destination, "destinations.$name"), $sources, $site);
        }

        $default = $config['default_source'] ?? (isset($sources['default']) ? 'default' : array_key_first($sources));

        $types = [];
        foreach ($this->map($config, 'content_types') as $key => $type) {
            $types[(string) $key] = $this->contentType((string) $key, $this->array($type, "content_types.$key"), (string) $default, $this->map($config, 'content_types'), $site, $sources);
        }

        return new Descriptor(
            sources: $sources,
            defaultSource: (string) $default,
            contentTypes: $types,
            search: $this->search($this->map($config, 'search'), array_keys(array_filter($types, fn (ContentType $type): bool => $type->searchable))),
            routes: $this->routes($this->map($config, 'routes')),
            webhook: $this->webhook($this->map($config, 'cache_flush_webhook')),
            limits: $this->limits($this->map($config, 'limits')),
            http: HttpConfig::from($config),
            cache: CacheConfig::from($this->map($config, 'cache')),
            related: RelatedConfig::from($this->map($config, 'related')),
            destinations: $destinations,
            localization: $site,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function source(string $name, array $data, LocalizationConfig $site): Source
    {
        $webhook = $this->map($data, 'cache_flush_webhook');
        $flush = $this->map($this->map($data, 'flush_cache'), 'also');

        return new Source(
            name: $name,
            baseUrl: rtrim($this->baseUrl($data, "sources.$name"), '/'),
            jsonapiPath: '/'.(trim((string) ($data['jsonapi_path'] ?? ''), '/') ?: 'jsonapi'),
            filesPath: ($files = trim((string) ($data['files_path'] ?? ''), '/')) === '' ? '' : '/'.$files,
            frontendUrl: isset($data['frontend_url']) && $data['frontend_url'] !== '' ? rtrim((string) $data['frontend_url'], '/') : null,
            webhookSecret: isset($webhook['secret']) && $webhook['secret'] !== '' ? (string) $webhook['secret'] : null,
            webhookTolerance: isset($webhook['tolerance']) ? (int) $webhook['tolerance'] : null,
            flushAlsoSources: array_values(array_map('strval', (array) ($flush['sources'] ?? []))),
            overrides: $this->httpOverrides($data, "sources.$name"),
            localization: $this->sourceLocalization($data['localization'] ?? null, $site, "sources.$name.localization"),
        );
    }

    /**
     * The site's block: absent is disabled; `enabled => false` is declared but inert. Whether the codes and
     * their number make sense is the validator's.
     */
    private function localization(mixed $block, string $at): LocalizationConfig
    {
        if ($block === null || $block === false) {
            return new LocalizationConfig(declared: $block === false);
        }

        $data = $this->array($block, $at);

        return new LocalizationConfig(
            enabled: (bool) ($data['enabled'] ?? false),
            languages: $this->languageCodes($data['languages'] ?? [], "$at.languages"),
            defaultLanguage: $this->languageCode($data['default_language'] ?? null, "$at.default_language"),
            declared: true,
        );
    }

    /**
     * A Source's languages: the site's unless the block narrows them or sets its own default; `false`, or a
     * site that is not localized, makes it monolingual.
     */
    private function sourceLocalization(mixed $block, LocalizationConfig $site, string $at): LocalizationConfig
    {
        if (! $site->enabled || $block === false) {
            return new LocalizationConfig(declared: $block !== null);
        }

        if ($block === null) {
            return new LocalizationConfig(true, $site->languages, $site->defaultLanguage);
        }

        if (! is_array($block)) {
            throw InvalidDescriptor::because($at, 'an array is required (or false for a monolingual Source)');
        }

        $data = $block;

        return new LocalizationConfig(
            enabled: true,
            languages: array_key_exists('languages', $data) ? $this->languageCodes($data['languages'], "$at.languages") : $site->languages,
            defaultLanguage: $this->languageCode($data['default_language'] ?? null, "$at.default_language") ?? $site->defaultLanguage,
            declared: true,
        );
    }

    /**
     * @return list<string>
     */
    /**
     * The Drupal alias prefix: one string, or for a localized type a map of language code to the prefix Drupal's
     * aliases carry in that language (`['en' => 'author', 'es' => 'autor']`). A map names the site's default
     * language and only languages the type is served in; a language it leaves out uses the default's prefix.
     *
     * @param  list<string>  $languages  The languages the type is served in.
     * @return array{0: string, 1: array<string, string>} The default language's prefix, and the per-language map ([] for a string).
     */
    private function aliasPrefix(mixed $value, bool $localized, array $languages, string $default, string $at): array
    {
        if (! is_array($value)) {
            return [trim((string) $value, '/'), []];
        }

        if (! $localized) {
            throw InvalidDescriptor::because($at, 'a map of languages needs a localized content type; give a single prefix string');
        }

        $map = [];
        foreach ($value as $code => $prefix) {
            $code = $this->languageCode((string) $code, $at) ?? throw InvalidDescriptor::because($at, 'language codes must be non-empty strings');

            if (! in_array($code, $languages, true)) {
                throw InvalidDescriptor::because("$at.$code", "[$code] is not a language this content type is served in (".implode(', ', $languages).')');
            }
            if (! is_string($prefix)) {
                throw InvalidDescriptor::because("$at.$code", 'a prefix string is required (empty for none)');
            }

            $map[$code] = trim($prefix, '/');
        }

        if (! array_key_exists($default, $map)) {
            throw InvalidDescriptor::because($at, "the map must include the site's default language [$default]");
        }

        return [$map[$default], $map];
    }

    /**
     * The public path structure: one string, or for a localized type a map of language code to the structure that
     * language is served at (`['en' => 'tag/{alias}', 'es' => 'etiqueta/{alias}']`). A map names the site's default
     * language and only languages the type is served in; a language it leaves out uses the default's structure.
     * Whether the entries share one shape is checked by the validator.
     *
     * @param  list<string>  $languages  The languages the type is served in.
     * @return array{0: PathStructure, 1: array<string, PathStructure>} The default language's structure, and the per-language map ([] for a string).
     */
    private function pathStructure(mixed $value, bool $localized, array $languages, string $default, string $at): array
    {
        if (! is_array($value) || array_is_list($value)) {
            return [PathStructure::parse($value, $at), []];
        }

        if (! $localized) {
            throw InvalidDescriptor::because($at, 'a map of languages needs a localized content type; give a single path structure string');
        }

        $map = [];
        foreach ($value as $code => $structure) {
            $code = $this->languageCode((string) $code, $at) ?? throw InvalidDescriptor::because($at, 'language codes must be non-empty strings');

            if (! in_array($code, $languages, true)) {
                throw InvalidDescriptor::because("$at.$code", "[$code] is not a language this content type is served in (".implode(', ', $languages).')');
            }

            $map[$code] = PathStructure::parse($structure, "$at.$code");
        }

        if (! array_key_exists($default, $map)) {
            throw InvalidDescriptor::because($at, "the map must include the site's default language [$default]");
        }

        return [$map[$default], $map];
    }

    private function languageCodes(mixed $value, string $at): array
    {
        if (! is_array($value)) {
            throw InvalidDescriptor::because($at, 'a list of language codes is required, e.g. [\'en\', \'es\']');
        }

        return array_values(array_map(fn (mixed $code): string => $this->languageCode($code, $at) ?? throw InvalidDescriptor::because($at, 'language codes must be non-empty strings'), $value));
    }

    private function languageCode(mixed $value, string $at): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw InvalidDescriptor::because($at, 'a language code (a string) is required');
        }

        return strtolower(trim($value)) ?: null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, Source>  $sources
     */
    private function destination(string $name, array $data, array $sources, LocalizationConfig $site): Destination
    {
        $at = "destinations.$name";

        if (($writes = array_intersect(['retries', 'retry_delay_ms'], array_keys($data))) !== []) {
            throw InvalidDescriptor::because($at.'.'.reset($writes), 'writes are never retried (a repeated POST could create the content twice); only [timeout, connect_timeout] may be set');
        }

        $sourceName = RawValue::nullableString($data, 'source', $at);
        $source = $sourceName === null ? null : ($sources[$sourceName] ?? null);
        $declaresBaseUrl = array_key_exists('base_url', $data);
        $ownBaseUrl = RawValue::nullableString($data, 'base_url', $at);
        $block = $data['localization'] ?? null;
        $declaresLanguages = $site->enabled && is_array($block);

        // Absent inherits the named Source's languages; `false` opts out. A site that is not localized makes it inert.
        $languages = match (true) {
            ! $site->enabled || $block === false => [],
            is_array($block) => $this->languageCodes($block['languages'] ?? [], "$at.localization.languages"),
            default => $source?->localization->languages ?? [],
        };

        return new Destination(
            name: $name,
            auth: $this->destinationAuth($this->map($data, 'auth'), $data, $at),
            source: $sourceName,
            baseUrl: $source?->baseUrl ?? ($ownBaseUrl === null ? null : rtrim($ownBaseUrl, '/')),
            jsonapiPath: $source !== null ? $source->jsonapiPath : '/'.(trim((string) ($data['jsonapi_path'] ?? ''), '/') ?: 'jsonapi'),
            declaresBaseUrl: $declaresBaseUrl,
            overrides: $this->httpOverrides(array_intersect_key($data, array_flip(Destination::HTTP_KEYS)), $at),
            languages: $languages,
            declaresLanguages: $declaresLanguages,
        );
    }

    /**
     * @param  array<string, mixed>  $auth
     * @param  array<string, mixed>  $entry  The whole Destination entry, to tell a missing `auth` from an empty one.
     */
    private function destinationAuth(array $auth, array $entry, string $at): DestinationAuth
    {
        if (! isset($entry['auth'])) {
            throw InvalidDescriptor::because("$at.auth", 'required: every upload is authenticated, e.g. [\'type\' => \'basic\', \'username\' => env(\'X\'), \'password\' => env(\'Y\')]');
        }

        $type = $this->enum(AuthType::class, $auth['type'] ?? AuthType::Basic->value, "$at.auth.type");

        if (($extra = array_diff(array_keys($auth), ['type', ...$type->keys()])) !== []) {
            throw InvalidDescriptor::because("$at.auth", sprintf('[%s] is not a key of auth type [%s]; it takes [%s]', implode(', ', $extra), $type->value, implode(', ', $type->keys())));
        }

        return new DestinationAuth(
            type: $type,
            username: RawValue::nullableString($auth, 'username', "$at.auth"),
            password: RawValue::nullableString($auth, 'password', "$at.auth"),
        );
    }

    /**
     * The HTTP settings this Source declares itself; the others come from the shared ones.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function httpOverrides(array $data, string $at): array
    {
        $overrides = array_filter(array_intersect_key($data, array_flip(HttpConfig::KEYS)), fn (mixed $value): bool => $value !== null && $value !== '');

        // Shape errors surface here; the range is the validator's.
        (new HttpConfig)->with($overrides, $at);

        return $overrides;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function baseUrl(array $data, string $at): string
    {
        return is_string($data['base_url'] ?? null)
            ? $data['base_url']
            : throw InvalidDescriptor::because("$at.base_url", 'a string is required: the URL of the Drupal site, e.g. env(\'DRUPAL_BASE_URL\')');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rawTypes  Every content type's raw configuration, to expand dotted includes.
     * @param  array<string, Source>  $sources
     */
    private function contentType(string $key, array $data, string $defaultSource, array $rawTypes, LocalizationConfig $site, array $sources): ContentType
    {
        $at = "content_types.$key";
        $entityType = $this->string($data, 'entity_type', $at);
        // Only a node can be a Primary; `role` is written to pick a Page or Reference instead.
        $role = isset($data['role'])
            ? $this->enum(Role::class, $data['role'], "$at.role")
            : Role::defaultFor($entityType);
        $bundle = isset($data['bundle']) ? $this->string($data, 'bundle', $at) : $entityType;
        $listing = $this->map($data, 'listing');
        $search = $this->map($data, 'search');
        $searchable = (bool) ($search['enabled'] ?? $role === Role::Primary);
        $sourceName = (string) ($data['source'] ?? $defaultSource);
        $flag = (bool) ($data['localization'] ?? false);
        $localized = $flag && $site->enabled && ($sources[$sourceName]->localization->enabled ?? false);
        [$aliasPrefix, $aliasPrefixes] = $this->aliasPrefix($data['alias_prefix'] ?? $key, $localized, $sources[$sourceName]->localization->languages ?? [], (string) $site->defaultLanguage, "$at.alias_prefix");
        $pathStructure = isset($data['path_structure'])
            ? $this->pathStructure($data['path_structure'], $localized, $sources[$sourceName]->localization->languages ?? [], (string) $site->defaultLanguage, "$at.path_structure")
            : [PathStructure::default($key), []];
        [$routes, $localizedRoutes] = $this->pageRoutes($this->map($data, 'routes'), $site, "$at.routes");

        $fields = [];
        $reserved = [];
        foreach ($this->map($data, 'fields') as $name => $field) {
            $field = $this->array($field, "$at.fields.$name");

            // Reserved entries locate what every entity has, so they never become ordinary fields.
            if (in_array((string) $name, ContentType::RESERVED_FIELDS, true)) {
                $reserved[(string) $name] = $this->reservedField($field, "$at.fields.$name");

                continue;
            }

            $fields[(string) $name] = $this->field((string) $name, $field, "$at.fields.$name");
        }

        $relations = [];
        foreach ($this->map($data, 'relations') as $name => $relation) {
            $relations[(string) $name] = $this->relation((string) $name, $this->array($relation, "$at.relations.$name"), "$at.relations.$name");
        }

        $filters = [];
        foreach ($this->map($search, 'filters') as $name => $filter) {
            $filters[(string) $name] = $this->filter((string) $name, $this->array($filter, "$at.search.filters.$name"), "$at.search.filters.$name");
        }

        $conditions = [];
        foreach ($this->map($data, 'conditions') as $position => $condition) {
            $conditions[] = $this->condition($this->array($condition, "$at.conditions.$position"), "$at.conditions.$position");
        }

        return new ContentType(
            key: $key,
            role: $role,
            source: $sourceName,
            entityType: $entityType,
            bundle: $bundle,
            // Defaults to JSON:API's own path; JSON:API Extras may move the resource.
            collectionPath: isset($data['collection_path']) && trim((string) $data['collection_path'], '/') !== ''
                ? trim((string) $data['collection_path'], '/')
                : $entityType.'/'.$bundle,
            pathStructure: $pathStructure[0],
            pathStructures: $pathStructure[1],
            aliasPrefix: $aliasPrefix,
            aliasPrefixes: $aliasPrefixes,
            listingPath: isset($listing['path']) ? '/'.trim((string) $listing['path'], '/') : null,
            fields: $fields,
            relations: $relations,
            includes: array_map(fn (mixed $names): array => array_values(array_map('strval', (array) $names)), $this->map($data, 'includes')),
            filters: $filters,
            sorts: array_map('strval', $this->map($search, 'sorts')),
            searchable: $searchable,
            conditions: $conditions,
            titleAttribute: isset($search['title_attribute']) ? (string) $search['title_attribute'] : null,
            defaultSort: isset($listing['default_sort']) ? (string) $listing['default_sort'] : null,
            perPage: isset($listing['per_page']) ? (int) $listing['per_page'] : null,
            termFields: array_key_exists('term_fields', $search)
                ? array_map('intval', $this->map($search, 'term_fields'))
                : ($searchable ? [$this->defaultTitleAttribute($data, $entityType) => 1] : []),
            relatedTermFields: array_map('intval', $this->map($search, 'related_term_fields')),
            referencedBy: array_map('strval', $this->map($data, 'referenced_by')),
            optional: (bool) ($data['optional'] ?? false),
            seo: isset($data['seo']) ? $this->seo($this->array($data['seo'], "$at.seo")) : null,
            views: array_map('strval', $this->map($data, 'views')),
            routes: $routes,
            suggestSubtitle: isset($search['suggest_subtitle']) ? (string) $search['suggest_subtitle'] : null,
            dottedIncludes: $this->dottedIncludes($relations, $this->map($data, 'includes'), $rawTypes, $at),
            decorator: isset($data['decorator']) ? (string) $data['decorator'] : null,
            pathSource: $reserved['path'] ?? null,
            internalIdSources: array_intersect_key($reserved, ['nid' => true, 'tid' => true]),
            localized: $localized,
            localizationFlag: $flag,
            localizedRoutes: $localizedRoutes,
            languages: $localized ? $sources[$sourceName]->localization->languages : [],
            siteLanguage: (string) $site->defaultLanguage,
            sourceLanguage: ($sources[$sourceName] ?? null)?->localization->defaultLanguage ?? $site->defaultLanguage ?? 'en',
            served: $role !== Role::Page && $role !== Role::Reference && (PathCapability::tryFrom($entityType) !== null || isset($data['path_structure']) || isset($listing['path'])),
        );
    }

    /**
     * A Page's `routes`: a slug maps to one URL, or to a URL per language.
     *
     * @param  array<string, mixed>  $data
     * @return array{array<string, string>, array<string, array<string, string>>} The URL per slug (a map's default language), and the maps.
     */
    private function pageRoutes(array $data, LocalizationConfig $site, string $at): array
    {
        $urls = [];
        $maps = [];

        foreach ($data as $slug => $entry) {
            if (! is_array($entry)) {
                $urls[(string) $slug] = (string) $entry;

                continue;
            }

            $map = [];
            foreach ($entry as $code => $url) {
                $map[$this->languageCode((string) $code, "$at.$slug") ?? throw InvalidDescriptor::because("$at.$slug", 'language codes must be non-empty')] = (string) $url;
            }

            if ($map === []) {
                throw InvalidDescriptor::because("$at.$slug", 'a URL, or a map of language code to URL, is required');
            }

            $maps[(string) $slug] = $map;
            // The URL the default (unprefixed) routes serve; the validator reports a map that has none.
            $urls[(string) $slug] = $map[$site->defaultLanguage ?? ''] ?? reset($map);
        }

        return [$urls, $maps];
    }

    /**
     * What a searchable type matches a typed term against when it names no `search.term_fields`.
     *
     * @param  array<string, mixed>  $data
     */
    private function defaultTitleAttribute(array $data, string $entityType): string
    {
        $search = $this->map($data, 'search');

        return (string) ($search['title_attribute'] ?? $this->map($search, 'sorts')['title'] ?? ($entityType === 'node' ? 'title' : 'name'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function condition(array $data, string $at): Condition
    {
        return new Condition(
            attribute: $this->string($data, 'attribute', $at),
            operator: strtoupper($this->string($data, 'operator', $at)),
            value: $data['value'] ?? null,
            filterable: (bool) ($data['filterable'] ?? false),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function field(string $name, array $data, string $at): Field
    {
        return new Field(
            name: $name,
            source: $this->string($data, 'source', $at),
            type: $this->enum(FieldType::class, $data['type'] ?? 'string', "$at.type"),
            required: (bool) ($data['required'] ?? false),
            length: isset($data['length']) ? (int) $data['length'] : null,
        );
    }

    /**
     * A reserved `fields` entry: only its `source`.
     *
     * @param  array<string, mixed>  $data
     */
    private function reservedField(array $data, string $at): string
    {
        if (($extra = array_diff(array_keys($data), ['source'])) !== []) {
            throw InvalidDescriptor::because($at, 'only [source] is allowed here, got ['.implode(', ', $extra).']');
        }

        return $this->string($data, 'source', $at);
    }

    /**
     * Expands each `relation.relation` include entry one level; an entry that does not resolve is left
     * for the validator to report.
     *
     * @param  array<string, Relation>  $relations
     * @param  array<string, mixed>  $includes
     * @param  array<string, mixed>  $rawTypes
     * @return array<string, string>
     */
    private function dottedIncludes(array $relations, array $includes, array $rawTypes, string $at): array
    {
        $expanded = [];

        foreach ($includes as $names) {
            foreach ((array) $names as $name) {
                [$first, $second] = array_pad(explode('.', (string) $name, 2), 2, null);
                $target = $second === null ? null : ($relations[$first] ?? null)?->to;
                $raw = $target === null ? null : data_get($rawTypes, "$target.relations.$second");

                if (is_array($raw)) {
                    $expanded[(string) $name] = $relations[$first]->via.'.'.$this->relation($second, $raw, "$at.includes")->includePath();
                }
            }
        }

        return $expanded;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function relation(string $name, array $data, string $at): Relation
    {
        return new Relation(
            name: $name,
            kind: $this->enum(RelationKind::class, $data['type'] ?? 'content', "$at.type"),
            via: $this->string($data, 'via', $at),
            to: isset($data['to']) ? (string) $data['to'] : null,
            many: (bool) ($data['many'] ?? false),
            optional: (bool) ($data['optional'] ?? false),
            imageField: isset($data['image_field']) ? (string) $data['image_field'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function filter(string $key, array $data, string $at): Filter
    {
        return new Filter(
            key: $key,
            type: $this->enum(FilterType::class, $data['type'] ?? null, "$at.type"),
            relation: isset($data['relation']) ? (string) $data['relation'] : null,
            nativePath: isset($data['native_path']) ? (string) $data['native_path'] : null,
            firstYear: isset($data['first_year']) ? (int) $data['first_year'] : null,
            fields: $this->booleanFields($data, $at),
            match: $this->enum(BooleanMatch::class, $data['match'] ?? 'any', "$at.match"),
            label: isset($data['label']) ? (string) $data['label'] : null,
            labels: array_map('strval', $this->map($data, 'labels')),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, BooleanField>
     */
    private function booleanFields(array $data, string $at): array
    {
        $fields = [];

        foreach ($this->map($data, 'fields') as $parameter => $field) {
            $field = $this->array($field, "$at.fields.$parameter");
            $fields[(string) $parameter] = new BooleanField(isset($field['native']) ? (string) $field['native'] : null, (bool) ($field['present'] ?? false));
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function seo(array $data): SeoConfig
    {
        // The description may be a bare field name or a field with a length cap.
        $description = $data['description'] ?? null;
        $descriptionField = is_array($description) ? ($description['field'] ?? null) : $description;

        return new SeoConfig(
            title: isset($data['title']) ? (string) $data['title'] : null,
            description: $descriptionField === null ? null : (string) $descriptionField,
            descriptionMax: is_array($description) ? (int) ($description['max'] ?? 160) : 160,
            image: isset($data['image']) ? (string) $data['image'] : null,
            author: isset($data['author']) ? (string) $data['author'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $searchableTypes  The tabs when `search.tabs` is not set.
     */
    private function search(array $data, array $searchableTypes): SearchConfig
    {
        $suggestions = $this->map($data, 'suggestions');
        $term = $this->map($data, 'term');
        $defaults = new SearchConfig;

        return new SearchConfig(
            enabled: (bool) ($data['enabled'] ?? $defaults->enabled),
            tabs: array_values(array_map('strval', (array) ($data['tabs'] ?? $searchableTypes))),
            perPage: (int) ($data['per_page'] ?? $defaults->perPage),
            nativeLimit: (int) ($data['native_limit'] ?? $defaults->nativeLimit),
            cacheSeconds: (int) ($data['cache'] ?? $defaults->cacheSeconds),
            suggestionLimit: (int) ($suggestions['limit'] ?? $defaults->suggestionLimit),
            suggestionQuotas: array_map('intval', $this->map($suggestions, 'quotas')),
            termMin: (int) ($term['min'] ?? $defaults->termMin),
            termMax: (int) ($term['max'] ?? $defaults->termMax),
            termMaxWords: (int) ($term['max_words'] ?? $defaults->termMaxWords),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function routes(array $data): RoutesConfig
    {
        $defaults = new RoutesConfig;

        return new RoutesConfig(
            auto: (bool) ($data['auto'] ?? $defaults->auto),
            prefix: trim((string) ($data['prefix'] ?? $defaults->prefix), '/'),
            middleware: array_values(array_map('strval', (array) ($data['middleware'] ?? $defaults->middleware))),
            aliasPattern: (string) ($data['alias_pattern'] ?? $defaults->aliasPattern),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function webhook(array $data): WebhookConfig
    {
        $defaults = new WebhookConfig;

        return new WebhookConfig(
            path: '/'.trim((string) ($data['path'] ?? $defaults->path), '/'),
            tolerance: (int) ($data['tolerance'] ?? $defaults->tolerance),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function limits(array $data): LimitsConfig
    {
        $defaults = new LimitsConfig;

        return new LimitsConfig(
            content: (int) ($data['content'] ?? $defaults->content),
            searchSuggest: (int) ($data['search_suggest'] ?? $defaults->searchSuggest),
            cacheFlushWebhook: (int) ($data['cache_flush_webhook'] ?? $defaults->cacheFlushWebhook),
        );
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    private function enum(string $enum, mixed $value, string $at): BackedEnum
    {
        $case = is_string($value) ? $enum::tryFrom($value) : null;

        return $case ?? throw InvalidDescriptor::because($at, sprintf(
            'expected one of [%s], got [%s]',
            implode(', ', array_map(fn (BackedEnum $c): string => (string) $c->value, $enum::cases())),
            is_scalar($value) ? (string) $value : gettype($value),
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function string(array $data, string $key, string $at): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : throw InvalidDescriptor::because("$at.$key", 'a string is required');
    }

    /**
     * @return array<string, mixed>
     */
    private function array(mixed $value, string $at): array
    {
        return is_array($value) ? $value : throw InvalidDescriptor::because($at, 'an array is required');
    }

    /**
     * An optional sub-array; absent means empty.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function map(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        return is_array($value) ? $value : throw InvalidDescriptor::because($key, 'an array is required');
    }
}
