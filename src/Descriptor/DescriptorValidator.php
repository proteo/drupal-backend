<?php

namespace Proteo\DrupalBackend\Descriptor;

use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\EntityClassResolver;
use Proteo\DrupalBackend\Content\EntityDecorator;
use Proteo\DrupalBackend\Search\Capabilities;

/**
 * Offline checks that the parts of a descriptor fit together. No network.
 */
class DescriptorValidator
{
    /** Names the Entity base class owns. */
    public const array BUILT_IN_NAMES = ['id', 'type', 'path', 'url', 'nid', 'tid'];

    /** What a language code looks like: lowercase, as it serves for Drupal's langcode, the URL prefix and `hreflang`. */
    public const string LANGUAGE_CODE = '/^[a-z]{2,3}(-[a-z0-9]+)*$/';

    /** The first segment of the search page's URL. */
    private const string SEARCH_PATH = 'search';

    /** URL parameters of the search page. */
    public const array RESERVED_PARAMETERS = ['q', 'sort', 'tab', 'page'];

    /**
     * @param  ?EntityClassResolver  $entities  Without it the Entity classes are not checked.
     */
    public function __construct(private readonly ?EntityClassResolver $entities = null) {}

    /**
     * @param  ?Capabilities  $capabilities  What the bound search backend can do; without it the rules that depend on it are skipped,
     *                                       since the descriptor loads before the backend can be resolved.
     * @return list<string> One message per problem; empty when the descriptor is sound.
     */
    public function problems(Descriptor $descriptor, ?Capabilities $capabilities = null): array
    {
        $problems = [];

        $this->settings($descriptor, $problems);
        $this->sources($descriptor, $problems);
        $this->destinations($descriptor, $problems);
        $this->localization($descriptor, $problems);

        foreach ($descriptor->contentTypes as $type) {
            $this->contentType($descriptor, $type, $capabilities, $problems);
        }

        $this->pages($descriptor, $problems);
        $this->listings($descriptor, $problems);
        $this->shapes($descriptor, $problems);
        $this->search($descriptor, $capabilities, $problems);
        $this->routeCollisions($descriptor, $problems);

        return $problems;
    }

    /**
     * The numbers and patterns declared raw in the config: the factory casts them, the range is checked here.
     *
     * @param  list<string>  $problems
     */
    private function settings(Descriptor $descriptor, array &$problems): void
    {
        array_push($problems, ...$descriptor->http->problems('drupal'), ...$descriptor->cache->problems(), ...$descriptor->related->problems());

        // The store must be one the application defines, which only the application knows.
        if ($descriptor->cache->store !== null && ! array_key_exists($descriptor->cache->store, (array) config('cache.stores', []))) {
            $problems[] = "drupal.cache.store: [{$descriptor->cache->store}] is not a store in config/cache.php.";
        }

        if ($descriptor->webhook->tolerance < 1) {
            $problems[] = "cache_flush_webhook.tolerance: [{$descriptor->webhook->tolerance}] must be at least 1 second.";
        }

        foreach (['content' => $descriptor->limits->content, 'search_suggest' => $descriptor->limits->searchSuggest, 'cache_flush_webhook' => $descriptor->limits->cacheFlushWebhook] as $name => $limit) {
            if ($limit < 1) {
                $problems[] = "limits.$name: [$limit] must be at least 1 request per minute.";
            }
        }

        if (@preg_match('{^(?:'.$descriptor->routes->aliasPattern.')$}', '') === false) {
            $problems[] = "routes.alias_pattern: [{$descriptor->routes->aliasPattern}] is not a valid regular expression.";
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function sources(Descriptor $descriptor, array &$problems): void
    {
        if (! isset($descriptor->sources[$descriptor->defaultSource])) {
            $problems[] = "sources: the default source [$descriptor->defaultSource] is not declared.";
        }

        foreach ($descriptor->sources as $source) {
            if (preg_match('#^https?://[^/\s]+#i', $source->baseUrl) !== 1) {
                $problems[] = "sources.$source->name.base_url: [$source->baseUrl] must start with http:// or https:// and name a host.";
            }

            if ($source->webhookTolerance !== null && $source->webhookTolerance < 1) {
                $problems[] = "sources.$source->name.cache_flush_webhook.tolerance: [$source->webhookTolerance] must be at least 1 second.";
            }

            array_push($problems, ...$descriptor->http->with($source->overrides, "sources.$source->name")->problems("sources.$source->name"));

            foreach ($source->flushAlsoSources as $other) {
                if (! isset($descriptor->sources[$other])) {
                    $problems[] = "sources.$source->name.flush_cache.also.sources: unknown source [$other].";
                }
            }
        }
    }

    /**
     * Blank credentials are not a problem here: they depend on the environment and are reported on first use.
     *
     * @param  list<string>  $problems
     */
    private function destinations(Descriptor $descriptor, array &$problems): void
    {
        foreach ($descriptor->destinations as $destination) {
            $at = "destinations.$destination->name";

            if ($destination->source !== null && ! isset($descriptor->sources[$destination->source])) {
                $problems[] = "$at.source: unknown source [$destination->source].";
            }

            if ($destination->source !== null && $destination->declaresBaseUrl) {
                $problems[] = "$at: declare either source or base_url, not both.";
            } elseif ($destination->source === null && ! $destination->declaresBaseUrl) {
                $problems[] = "$at: declare either source (to reuse a source's address) or base_url.";
            }

            if ($destination->baseUrl !== null && preg_match('#^https?://[^/\s]+#i', $destination->baseUrl) !== 1) {
                $problems[] = "$at.base_url: [$destination->baseUrl] must start with http:// or https:// and name a host.";
            }

            $source = $destination->source !== null ? ($descriptor->sources[$destination->source]->overrides ?? []) : [];
            array_push($problems, ...$descriptor->http->with($source, $at)->with($destination->overrides, $at)->problems($at));
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function contentType(Descriptor $descriptor, ContentType $type, ?Capabilities $capabilities, array &$problems): void
    {
        $at = "content_types.$type->key";

        if (in_array($type->key, ['alias', 'contentType'], true)) {
            $problems[] = "$at: [$type->key] is a route parameter name and cannot be a content type key.";
        }

        $this->wildcards($descriptor, $type, $problems);

        if (! isset($descriptor->sources[$type->source])) {
            $problems[] = "$at.source: unknown source [$type->source].";
        }

        foreach (array_keys($type->fields) as $name) {
            if (in_array($name, self::BUILT_IN_NAMES, true)) {
                $problems[] = "$at.fields.$name: [$name] is a built-in name of every entity and cannot be a field.";
            }
            if (isset($type->relations[$name])) {
                $problems[] = "$at: [$name] is declared as both a field and a relation.";
            }
        }

        $this->reservedFields($type, $problems);

        foreach ($type->relations as $relation) {
            $this->relation($descriptor, $type, $relation, $problems);
        }

        foreach ($type->includes as $context => $names) {
            foreach ($names as $name) {
                if (str_contains($name, '.')) {
                    $this->dottedInclude($descriptor, $type, $name, "$at.includes.$context", $problems);
                } elseif (! isset($type->relations[$name])) {
                    $problems[] = "$at.includes.$context: unknown relation [$name].";
                }
            }
        }

        $this->role($descriptor, $type, $problems);
        $this->conditions($type, $problems);

        $parameters = [];
        foreach ($type->filters as $filter) {
            $this->filter($descriptor, $type, $filter, $capabilities, $problems);

            foreach ($filter->parameters() as $parameter) {
                if (in_array($parameter, self::RESERVED_PARAMETERS, true)) {
                    $problems[] = "$at.search.filters.$filter->key: [$parameter] is reserved for the search page.";
                }
                if (isset($parameters[$parameter])) {
                    $problems[] = "$at.search.filters.$filter->key: the URL parameter [$parameter] is already used by filter [{$parameters[$parameter]}].";
                }
                $parameters[$parameter] = $filter->key;
            }
        }

        if ($type->seo !== null) {
            foreach (['title' => $type->seo->title, 'description' => $type->seo->description, 'image' => $type->seo->image, 'author' => $type->seo->author] as $slot => $name) {
                if ($name !== null && ! isset($type->fields[$name]) && ! isset($type->relations[$name])) {
                    $problems[] = "$at.seo.$slot: unknown field or relation [$name].";
                } elseif ($name !== null && isset($type->fields[$name]) && ! $type->fields[$name]->type->hasText()) {
                    $problems[] = "$at.seo.$slot: [$name] is an object field and has no text to show.";
                }
            }
        }

        if ($type->perPage !== null && $type->perPage < 1) {
            $problems[] = "$at.listing.per_page: [$type->perPage] must be at least 1.";
        }

        $class = $this->entities?->find($type);

        if ($class !== null && ! is_a($class, Entity::class, true)) {
            $problems[] = "$at: [$class] is found by name for entity type [$type->entityType] and bundle [$type->bundle], so it must extend ".Entity::class.'.';
        }

        if ($type->decorator !== null && ! is_a($type->decorator, EntityDecorator::class, true)) {
            $problems[] = "$at.decorator: [$type->decorator] must be a class implementing ".EntityDecorator::class.'.';
        }

        if ($type->routes !== [] && $type->role !== Role::Page) {
            $problems[] = "$at.routes: only a Page has routes.";
        }

        $this->typeLocalization($descriptor, $type, $problems);
    }

    /**
     * @param  list<string>  $problems
     */
    private function typeLocalization(Descriptor $descriptor, ContentType $type, array &$problems): void
    {
        $at = "content_types.$type->key";
        $site = $descriptor->localization;
        $source = $descriptor->sources[$type->source] ?? null;

        // An explicit `enabled => false` keeps the flags but ignores them; a missing block is a mistake.
        if ($type->localizationFlag && ! $site->declared) {
            $problems[] = "$at.localization: the type is localized but the site is not; declare the root `localization` block (enabled, languages, default_language).";
        } elseif ($type->localizationFlag && $site->enabled && $source !== null && ! $source->localization->enabled) {
            $problems[] = "$at.localization: Source [$type->source] is monolingual, so the type cannot be localized.";
        }

        $this->perLanguage($descriptor, $type, $type->aliasPrefix, "$at.alias_prefix", $problems);
        $this->perLanguage($descriptor, $type, $type->pathStructure, "$at.path_structure", $problems);

        foreach ($type->routes as $slug => $url) {
            $this->perLanguage($descriptor, $type, $url, "$at.routes.$slug", $problems);
        }
    }

    /**
     * A per-language map fits its type: the type is localized, each code is a language it is served in, and the
     * site's default language has an entry. The same rules for every key that may vary by language.
     *
     * @param  PerLanguage<mixed>  $value
     * @param  list<string>  $problems
     */
    private function perLanguage(Descriptor $descriptor, ContentType $type, PerLanguage $value, string $at, array &$problems): void
    {
        if (! $value->isMap()) {
            return;
        }

        if (! $type->localized) {
            $problems[] = "$at: a map of languages needs a localized content type; give a single value.";

            return;
        }

        foreach (array_keys($value->map) as $code) {
            if (! in_array($code, $type->languages, true)) {
                $problems[] = "$at.$code: [$code] is not a language this content type is served in (".implode(', ', $type->languages).').';
            }
        }

        $default = (string) $descriptor->localization->defaultLanguage;

        if (! array_key_exists($default, $value->map)) {
            $problems[] = "$at: the map must include the site's default language [$default].";
        }
    }

    /**
     * What the site, its Sources and its Destinations declare about languages. Nothing is checked while the
     * site's localization is off: it is inert.
     *
     * @param  list<string>  $problems
     */
    private function localization(Descriptor $descriptor, array &$problems): void
    {
        $site = $descriptor->localization;

        if (! $site->enabled) {
            return;
        }

        $this->languageList($site->languages, 'localization.languages', $problems);

        if (count($site->languages) < 2) {
            $problems[] = 'localization.languages: at least two languages are required (got '.count($site->languages).'); remove the block or set enabled to false for a monolingual site.';
        }

        if ($site->defaultLanguage === null) {
            $problems[] = 'localization.default_language: required when localization is enabled; one of ['.implode(', ', $site->languages).'].';
        } elseif (! in_array($site->defaultLanguage, $site->languages, true)) {
            $problems[] = "localization.default_language: [$site->defaultLanguage] is not one of the languages [".implode(', ', $site->languages).'].';
        }

        foreach ($descriptor->sources as $source) {
            $local = $source->localization;
            $at = "sources.$source->name.localization";

            if (! $local->enabled) {
                continue;
            }

            if ($local->languages !== $site->languages) {
                $this->languageList($local->languages, "$at.languages", $problems);
            }

            foreach (array_diff($local->languages, $site->languages) as $code) {
                $problems[] = "$at.languages: [$code] is not a site language.";
            }

            if (! in_array($local->defaultLanguage, $local->languages, true)) {
                $problems[] = "$at.default_language: [$local->defaultLanguage] must be one of the Source's languages [".implode(', ', $local->languages).'].';
            }

            if ($site->defaultLanguage !== null && ! in_array($site->defaultLanguage, $local->languages, true)) {
                $problems[] = "$at.languages: must include the site default language [$site->defaultLanguage].";
            }
        }

        foreach ($descriptor->destinations as $destination) {
            if (! $destination->declaresLanguages) {
                continue;
            }

            $at = "destinations.$destination->name.localization.languages";
            $this->languageList($destination->languages, $at, $problems);

            foreach (array_diff($destination->languages, $site->languages) as $code) {
                $problems[] = "$at: [$code] is not a site language.";
            }

            $source = $destination->source === null ? null : ($descriptor->sources[$destination->source] ?? null);

            if ($source !== null) {
                foreach (array_diff(array_intersect($destination->languages, $site->languages), $source->localization->languages) as $code) {
                    $problems[] = "$at: [$code] is not a language of Source [$source->name].";
                }
            }
        }
    }

    /**
     * @param  list<string>  $codes
     * @param  list<string>  $problems
     */
    private function languageList(array $codes, string $at, array &$problems): void
    {
        foreach ($codes as $code) {
            if (preg_match(self::LANGUAGE_CODE, $code) !== 1) {
                $problems[] = "$at: [$code] is not a language code; use lowercase letters and digits such as [en] or [pt-br].";
            }
        }

        foreach (array_keys(array_filter(array_count_values($codes), fn (int $count): bool => $count > 1)) as $code) {
            $problems[] = "$at: [$code] is listed twice.";
        }
    }

    /**
     * A non-default language code is the first URL segment of its localized routes, so no route may start with it.
     *
     * @param  list<string>  $problems
     */
    private function routeCollisions(Descriptor $descriptor, array &$problems): void
    {
        $codes = [];

        foreach ($descriptor->contentTypes as $type) {
            if ($type->localized) {
                array_push($codes, ...$descriptor->source($type->source)->localization->nonDefaultLanguages());
            }
        }

        $codes = array_unique($codes);

        if ($codes === []) {
            return;
        }

        $check = function (string $at, string $path) use ($codes, &$problems): void {
            $first = explode('/', trim($path, '/'))[0];

            if (in_array($first, $codes, true)) {
                $problems[] = "$at: starts with [$first], which is also a language's URL prefix; rename the segment or the language.";
            }
        };

        foreach ($descriptor->contentTypes as $type) {
            $at = "content_types.$type->key";

            if ($type->served) {
                foreach ([null, ...array_keys($type->pathStructure->map)] as $language) {
                    $literal = $type->pathStructure->for($language)->segments[0];
                    if (preg_match('/[{}]/', $literal) !== 1) {
                        $check($language === null ? "$at.path_structure" : "$at.path_structure.$language", $literal);
                    }
                }
                foreach ($type->aliasPrefix->values() as $prefix) {
                    if ($prefix !== '') {
                        $check("$at.alias_prefix", $prefix);
                    }
                }
            }

            if ($type->listingPath !== null) {
                $check("$at.listing.path", $type->listingPath);
            }

            foreach ($type->routes as $slug => $url) {
                foreach ($url->values() as $one) {
                    $check("$at.routes.$slug", $one);
                }
            }
        }

        if ($descriptor->search->enabled) {
            $check('search', self::SEARCH_PATH);
        }
    }

    /**
     * Where the path alias lives has no default: JSON:API Extras may rename or reshape it. The internal id is optional.
     *
     * @param  list<string>  $problems
     */
    private function reservedFields(ContentType $type, array &$problems): void
    {
        $at = "content_types.$type->key.fields.path";

        if ($type->hasAlias() && $type->pathSource === null) {
            $problems[] = "$at: required on ".PathCapability::names()." types; declare the Drupal attribute holding the path alias, e.g. ['source' => 'path'].";
        } elseif (! $type->hasAlias() && $type->pathSource !== null) {
            $problems[] = "$at: [$type->entityType] has no path alias; only ".PathCapability::names().' types declare a path.';
        } elseif ($type->pathSource === '') {
            $problems[] = "$at.source: must name the Drupal attribute holding the path alias.";
        }

        foreach ($type->internalIdSources as $key => $source) {
            $at = "content_types.$type->key.fields.$key";

            if ($key !== $type->internalIdKey()) {
                $problems[] = "$at: only ".PathCapability::forInternalIdKey($key)?->value." types declare [$key]".($type->internalIdKey() === null ? '.' : "; [$type->entityType] declares [{$type->internalIdKey()}].");
            } elseif ($source === '') {
                $problems[] = "$at.source: must name the Drupal attribute holding the internal id, e.g. drupal_internal__$key.";
            }
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function relation(Descriptor $descriptor, ContentType $type, Relation $relation, array &$problems): void
    {
        $at = "content_types.$type->key.relations.$relation->name";

        if (in_array($relation->name, self::BUILT_IN_NAMES, true)) {
            $problems[] = "$at: [$relation->name] is a built-in name of every entity and cannot be a relation.";
        }

        if ($relation->kind === RelationKind::Content) {
            if ($relation->to === null || ! isset($descriptor->contentTypes[$relation->to])) {
                $problems[] = "$at.to: unknown content type [".($relation->to ?? '').'].';
            }
        } elseif ($relation->to !== null) {
            $problems[] = "$at.to: a {$relation->kind->value} relation points at no content type.";
        }

        if ($relation->kind === RelationKind::File && $relation->many) {
            $problems[] = "$at.many: a file relation holds one file.";
        }

        if ($relation->imageField !== null && $relation->kind !== RelationKind::Image) {
            $problems[] = "$at.image_field: only an image relation has an image field.";
        }
    }

    /**
     * A dotted include is a relation of the type followed by a relation of that relation's target type.
     *
     * @param  list<string>  $problems
     */
    private function dottedInclude(Descriptor $descriptor, ContentType $type, string $name, string $at, array &$problems): void
    {
        $segments = explode('.', $name);

        if (count($segments) !== 2) {
            $problems[] = "$at: [$name] goes more than one level deep.";

            return;
        }

        $first = $type->relations[$segments[0]] ?? null;

        if ($first === null) {
            $problems[] = "$at: unknown relation [{$segments[0]}] in [$name].";
        } elseif ($first->kind !== RelationKind::Content || ! isset($descriptor->contentTypes[(string) $first->to])) {
            $problems[] = "$at: [{$segments[0]}] in [$name] must be a content relation to follow it.";
        } elseif (! isset($descriptor->contentTypes[(string) $first->to]->relations[$segments[1]])) {
            $problems[] = "$at: content type [$first->to] has no relation [{$segments[1]}] in [$name].";
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function role(Descriptor $descriptor, ContentType $type, array &$problems): void
    {
        $at = "content_types.$type->key";

        if ($type->suggestSubtitle !== null && ($type->relations[$type->suggestSubtitle] ?? null)?->kind !== RelationKind::Content) {
            $problems[] = "$at.search.suggest_subtitle: [$type->suggestSubtitle] is not a content relation of this type.";
        }

        // The entity type decides the role; `role` may only narrow a node to a Page or Reference.
        $isNode = Role::defaultFor($type->entityType) !== Role::Facet;
        if ($isNode && $type->role === Role::Facet) {
            $problems[] = "$at.role: a node is a Primary, Page or Reference, not a Facet.";
        }
        if (! $isNode && $type->role !== Role::Facet) {
            $problems[] = "$at.role: [$type->entityType] is not a node, so the content type is a Facet, not a {$type->role->value}.";
        }

        if ($type->searchable && ($type->role === Role::Page || $type->role === Role::Reference)) {
            $problems[] = "$at.search.enabled: a {$type->role->value} is never searchable.";
        }

        if ($type->role === Role::Facet) {
        }

        if ($type->role === Role::Reference) {
            if ($type->referencedBy === []) {
                $problems[] = "$at.referenced_by: a Reference is fetched through a field of another content type.";
            }
            foreach ($type->referencedBy as $holder => $field) {
                if (! isset($descriptor->contentTypes[$holder]->fields[$field])) {
                    $problems[] = "$at.referenced_by: content type [$holder] has no field [$field].";
                }
            }
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function conditions(ContentType $type, array &$problems): void
    {
        foreach ($type->conditions as $position => $condition) {
            $at = "content_types.$type->key.conditions.$position";

            if (! in_array($condition->operator, Condition::OPERATORS, true)) {
                $problems[] = "$at.operator: [$condition->operator] is not one of ".implode(', ', Condition::OPERATORS).'.';

                continue;
            }

            $isList = in_array($condition->operator, Condition::LISTS, true);
            $isNull = in_array($condition->operator, Condition::NULLS, true);

            if ($isNull && $condition->value !== null) {
                $problems[] = "$at.value: [$condition->operator] takes no value.";
            } elseif ($isList && (! is_array($condition->value) || $condition->value === [] || array_filter($condition->value, fn (mixed $v): bool => ! is_scalar($v)) !== [])) {
                $problems[] = "$at.value: [$condition->operator] takes a non-empty list of scalars.";
            } elseif (! $isList && ! $isNull && ! is_scalar($condition->value)) {
                $problems[] = "$at.value: [$condition->operator] takes one scalar value.";
            }
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function filter(Descriptor $descriptor, ContentType $type, Filter $filter, ?Capabilities $capabilities, array &$problems): void
    {
        $at = "content_types.$type->key.search.filters.$filter->key";

        switch ($filter->type) {
            case FilterType::Equals:
                $relation = $filter->relation === null ? null : ($type->relations[$filter->relation] ?? null);
                if ($relation === null || $relation->kind !== RelationKind::Content) {
                    $problems[] = "$at.relation: an equals filter compares against a content relation, got [".($filter->relation ?? '').'].';
                } elseif ($descriptor->isSearchable($type) && ($target = $descriptor->contentTypes[$relation->to] ?? null) !== null && $target->titleAttribute === null) {
                    // The choices of the filter are the target's entries, listed by their title.
                    $problems[] = "content_types.$target->key.search.title_attribute: required to offer the choices of filter [$filter->key].";
                }
                if ($filter->nativePath === null) {
                    $problems[] = "$at.native_path: an equals filter needs the filter path on the native collection.";
                }
                break;
            case FilterType::YearRange:
                if ($filter->nativePath === null) {
                    $problems[] = "$at.native_path: a year range needs the date path on the native collection.";
                }
                if ($filter->firstYear === null) {
                    $problems[] = "$at.first_year: a year range needs its first year.";
                }
                break;
            case FilterType::Boolean:
                if ($filter->fields === []) {
                    $problems[] = "$at.fields: a boolean filter needs at least one field.";
                }
                foreach ($filter->fields as $parameter => $field) {
                    if ($field->native === null && $capabilities !== null && ! $capabilities->indexOnlyBooleans) {
                        $problems[] = "$at.fields.$parameter.native: required; the bound search backend cannot answer a boolean that exists only in an index.";
                    }
                }
                break;
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function pages(Descriptor $descriptor, array &$problems): void
    {
        $slugs = [];

        foreach ($descriptor->ofRole(Role::Page) as $page) {
            foreach ($page->routes as $slug => $url) {
                if (isset($slugs[$slug])) {
                    $problems[] = "content_types.$page->key.routes: the slug [$slug] is already used by [{$slugs[$slug]}].";
                }
                $slugs[$slug] = $page->key;

                foreach ($url->values() as $one) {
                    if (! str_starts_with($one, '/')) {
                        $problems[] = "content_types.$page->key.routes.$slug: the URL must start with a slash.";
                    }
                }
            }
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function listings(Descriptor $descriptor, array &$problems): void
    {
        $paths = [];

        foreach ($descriptor->contentTypes as $type) {
            if ($type->listingPath === null) {
                continue;
            }
            if (isset($paths[$type->listingPath])) {
                $problems[] = "content_types.$type->key.listing.path: [$type->listingPath] is already used by [{$paths[$type->listingPath]}].";
            }
            $paths[$type->listingPath] = $type->key;
        }
    }

    /**
     * Wildcard segments: where they may appear and what they may name.
     *
     * @param  list<string>  $problems
     */
    private function wildcards(Descriptor $descriptor, ContentType $type, array &$problems): void
    {
        $names = $type->pathStructure->default->wildcards();

        if ($names === []) {
            return;
        }

        $at = "content_types.$type->key.path_structure";

        if (! $type->canHaveWildcardSegments()) {
            $problems[] = "$at: wildcard segments are only for served Primary node types; [$type->key] is not one. Remove [".implode(', ', $names).'].';
        }

        if ($type->internalIdSources !== []) {
            $problems[] = "$at: a type with wildcard segments cannot declare fields.nid or fields.tid, since its items must have an alias.";
        }

        foreach ($names as $position => $name) {
            if (in_array($name, array_slice($names, 0, $position), true)) {
                $problems[] = "$at: wildcard [$name] is repeated.";

                continue;
            }

            if (in_array($name, ['alias', 'contentType'], true)) {
                $problems[] = "$at: [$name] is a route parameter name and cannot be a wildcard.";

                continue;
            }

            if ($name === $type->key) {
                $problems[] = "$at: wildcard [$name] is the type itself.";

                continue;
            }

            $target = $descriptor->contentTypes[$name] ?? null;

            if ($target === null) {
                $problems[] = "$at: wildcard [$name] is not a declared content type.";
            } elseif ($target->pathCapability() === null) {
                $problems[] = "$at: wildcard [$name] names a [$target->entityType] type, which has no path alias; only ".PathCapability::names().' types can be bound.';
            } elseif ($target->pathStructure->default->wildcards() !== []) {
                $problems[] = "$at: wildcard [$name] names a type that has wildcard segments itself, so its Drupal path cannot be built from a bare value.";
            }
        }
    }

    /**
     * Two served types with the same shape match the same URLs, so the later one is never reached. Shapes that
     * differ in specificity (`topic/{alias}` and `{category}/{alias}`) are fine: the more specific is registered first.
     *
     * @param  list<string>  $problems
     */
    private function shapes(Descriptor $descriptor, array &$problems): void
    {
        $this->sameShape($descriptor, $problems);

        // One group per language: the default compares every served type's default structure, a non-default
        // language the structures of the types localized in it. Cross-group collisions are not checked.
        $groups = [];
        foreach ($descriptor->contentTypes as $type) {
            if (! $type->served) {
                continue;
            }

            $groups[''][] = [$type, null];

            foreach ($type->pathStructure->map as $language => $structure) {
                if (! $type->siteLocalization->isDefault($language)) {
                    $groups[$language][] = [$type, $language];
                }
            }
        }

        foreach ($groups as $members) {
            $seen = [];

            foreach ($members as [$type, $language]) {
                $structure = $type->pathStructure->for($language);
                $shape = $structure->shape();
                $at = "content_types.$type->key.path_structure".($language === null ? '' : ".$language");

                if (isset($seen[$shape])) {
                    $problems[] = "$at: [{$structure->routeUri()}] matches the same URLs as [{$seen[$shape]}], so [$type->key] would never be reached. Give one of them a different literal segment.";

                    continue;
                }

                $seen[$shape] = $type->key;
            }
        }
    }

    /**
     * A language's structure may differ from the default's in literal text only: the same segment count and the
     * same placeholder at every position.
     *
     * @param  list<string>  $problems
     */
    private function sameShape(Descriptor $descriptor, array &$problems): void
    {
        foreach ($descriptor->contentTypes as $type) {
            $default = $type->pathStructure->default;

            foreach ($type->pathStructure->map as $language => $structure) {
                if ($structure->placeholders() !== $default->placeholders()) {
                    $problems[] = "content_types.$type->key.path_structure.$language: [{$structure->routeUri()}] must have the same segment count and the same placeholders at the same positions as the default [{$default->routeUri()}]; only literal text may differ.";
                }
            }
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function search(Descriptor $descriptor, ?Capabilities $capabilities, array &$problems): void
    {
        $search = $descriptor->search;

        if (! $search->enabled) {
            return;
        }

        foreach (['cache' => $search->cacheSeconds, 'per_page' => $search->perPage, 'native_limit' => $search->nativeLimit, 'suggestions.limit' => $search->suggestionLimit, 'term.min' => $search->termMin, 'term.max_words' => $search->termMaxWords] as $name => $value) {
            if ($value < ($name === 'cache' ? 0 : 1)) {
                $problems[] = "search.$name: [$value] must be at least ".($name === 'cache' ? '0' : '1').'.';
            }
        }

        if ($search->termMin > $search->termMax) {
            $problems[] = "search.term: min [$search->termMin] cannot be more than max [$search->termMax].";
        }

        $searchable = $descriptor->searchableTypes();

        if ($searchable === []) {
            $problems[] = 'search: at least one searchable content type is required.';
        }

        $seen = [];

        foreach ($search->tabs as $key) {
            $tab = $descriptor->contentTypes[$key] ?? null;

            if ($tab === null) {
                $problems[] = "search.tabs: unknown content type [$key].";

                continue;
            }
            if (isset($seen[$key])) {
                $problems[] = "search.tabs: [$key] is listed twice.";
            }
            $seen[$key] = true;

            if (! $tab->searchable) {
                $problems[] = "search.tabs: [$key] is not searchable.";
            }
        }

        $filters = [];

        foreach ($searchable as $type) {
            $at = "content_types.$type->key";

            // A backend with its own fulltext may match a type without term fields.
            if ($type->termFields === [] && $capabilities !== null && ! $capabilities->fulltext) {
                $problems[] = "$at.search.term_fields: a searchable type needs at least one field to match a term against.";
            }

            foreach (array_keys($type->filters) as $name) {
                foreach ($type->filters[$name]->parameters() as $parameter) {
                    if (isset($filters[$parameter]) && $filters[$parameter] !== $type->key) {
                        $problems[] = "$at.search.filters.$name: [$parameter] is already used by [{$filters[$parameter]}]; filter keys are unique across types.";
                    }
                    $filters[$parameter] ??= $type->key;
                }
            }
        }

        foreach (array_keys($search->suggestionQuotas) as $key) {
            if (! isset($descriptor->contentTypes[$key])) {
                $problems[] = "search.suggestions.quotas: unknown content type [$key].";
            }
        }
    }
}
