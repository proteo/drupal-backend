<?php

namespace Proteo\DrupalBackend\Descriptor;

use Proteo\DrupalBackend\Content\ItemPath;

/**
 * One Drupal (entity type, bundle) pair and how the frontend serves it.
 */
final readonly class ContentType
{
    /** `fields` entries that locate what every entity has instead of declaring a field. */
    public const array RESERVED_FIELDS = ['path', 'nid', 'tid'];

    /**
     * @param  string  $collectionPath  Path of the JSON:API resource under `jsonapi_path`, e.g. "node/talk". Every collection and item request goes here.
     * @param  array<string, Field>  $fields
     * @param  array<string, Relation>  $relations
     * @param  array<string, list<string>>  $includes  Relation names per context (`item`, `listing`).
     * @param  array<string, Filter>  $filters
     * @param  array<string, string>  $sorts  Sort name to upstream sort.
     * @param  list<Condition>  $conditions  Rules the entities must satisfy to appear in lists, search and suggestions.
     * @param  array<string, int>  $termFields  Own fields matched by a typed term, with weights.
     * @param  array<string, int>  $relatedTermFields  Related paths matched by a typed term, with weights.
     * @param  array<string, string>  $referencedBy  Content type key to the field holding this type's UUID.
     * @param  array<string, string>  $routes  Page slug to URL; for a slug with a per-locale map, the site default language's URL.
     * @param  array<string, array<string, string>>  $localizedRoutes  Page slug to its per-locale URLs, for the slugs declared as a map.
     * @param  array{item?: string, index?: string}  $views
     * @param  array<string, string>  $dottedIncludes  Dotted include entries (`documents.file`) to their expanded path.
     * @param  ?class-string  $decorator  Optional EntityDecorator adding extras to the type's entities.
     * @param  ?string  $suggestSubtitle  Content relation whose first entry's name is shown beside a search suggestion.
     * @param  bool  $served  Whether the item and listing routes exist: a node or term has an alias; any other entity type opts in with `path_structure` or `listing.path`.
     * @param  ?string  $pathSource  Dot path into `attributes` holding the path alias, from the reserved `fields.path` entry.
     * @param  array<string, string>  $internalIdSources  The reserved `fields.nid` / `fields.tid` entries as declared, to their dot path.
     * @param  bool  $localized  Effective: the flag, the site enabled and the Source localized.
     * @param  bool  $localizationFlag  The type's own `localization` flag as declared, whatever the site and Source say.
     * @param  list<string>  $languages  The languages a localized type is served in (its Source's); empty otherwise.
     * @param  string  $siteLanguage  The site's default language, the one URLs leave unprefixed; meaningful for a localized type.
     * @param  string  $sourceLanguage  The language of a resource that carries no `langcode`: its Source's default.
     * @param  array<string, string>  $aliasPrefixes  Language code to alias prefix, when `alias_prefix` is a per-language map; `aliasPrefix` is the site default's.
     * @param  array<string, PathStructure>  $pathStructures  Language code to path structure, when `path_structure` is a per-language map; `pathStructure` is the site default's.
     */
    public function __construct(
        public string $key,
        public Role $role,
        public string $source,
        public string $entityType,
        public string $bundle,
        public string $collectionPath,
        public PathStructure $pathStructure,
        public string $aliasPrefix,
        public ?string $listingPath = null,
        public array $fields = [],
        public array $relations = [],
        public array $includes = [],
        public array $filters = [],
        public array $sorts = [],
        public bool $searchable = false,
        public array $conditions = [],
        public ?string $titleAttribute = null,
        public ?string $defaultSort = null,
        public ?int $perPage = null,
        public array $termFields = [],
        public array $relatedTermFields = [],
        public array $referencedBy = [],
        public bool $optional = false,
        public ?SeoConfig $seo = null,
        public array $views = [],
        public array $routes = [],
        public ?string $suggestSubtitle = null,
        public bool $served = true,
        public ?string $decorator = null,
        public array $dottedIncludes = [],
        public ?string $pathSource = null,
        public array $internalIdSources = [],
        public bool $localized = false,
        public bool $localizationFlag = false,
        public array $localizedRoutes = [],
        public array $languages = [],
        public string $siteLanguage = 'en',
        public string $sourceLanguage = 'en',
        public array $aliasPrefixes = [],
        public array $pathStructures = [],
    ) {}

    /**
     * The prefix Drupal's aliases of this type carry in a language: the language's entry of a per-language
     * `alias_prefix`, else the default one (the whole answer for a type that is not localized).
     */
    public function aliasPrefixFor(?string $language = null): string
    {
        return $language === null ? $this->aliasPrefix : ($this->aliasPrefixes[$language] ?? $this->aliasPrefix);
    }

    /**
     * The public path structure of a language: its entry of a per-language `path_structure`, else the default one
     * (the whole answer for a type that is not localized).
     */
    public function pathStructureFor(?string $language = null): PathStructure
    {
        return $language === null ? $this->pathStructure : ($this->pathStructures[$language] ?? $this->pathStructure);
    }

    /**
     * JSON:API resource name, e.g. "node--talk".
     */
    public function resourceType(): string
    {
        return $this->entityType.'--'.$this->bundle;
    }

    /**
     * Whether Drupal gives the entity a path alias: only nodes and terms do.
     */
    public function hasAlias(): bool
    {
        return $this->pathCapability() !== null;
    }

    /**
     * Whether a missing or failing resource of the type is tolerated: declared `optional`, or a Reference.
     */
    public function isOptional(): bool
    {
        return $this->optional || $this->role === Role::Reference;
    }

    /**
     * Whether the path structure may carry wildcard segments: only a served Primary node type.
     */
    public function canHaveWildcardSegments(): bool
    {
        return $this->served && $this->role === Role::Primary && $this->entityType === 'node';
    }

    /**
     * The reserved `fields` entry naming Drupal's internal id for this entity type: `nid` or `tid`.
     */
    public function internalIdKey(): ?string
    {
        return $this->pathCapability()?->internalIdKey();
    }

    /**
     * What the entity type can do with paths; null when it has no alias, internal id or system path.
     */
    public function pathCapability(): ?PathCapability
    {
        return PathCapability::tryFrom($this->entityType);
    }

    /**
     * Where the internal id lives. Declaring it opts unaliased items into being served at their system path.
     */
    public function internalIdSource(): ?string
    {
        $key = $this->internalIdKey();

        return $key === null ? null : ($this->internalIdSources[$key] ?? null);
    }

    /**
     * Rules sent upstream with a native request.
     *
     * @return list<Condition>
     */
    public function filterableConditions(): array
    {
        return array_values(array_filter($this->conditions, fn (Condition $c): bool => $c->filterable));
    }

    /**
     * Native rules tested in PHP after the page is fetched.
     *
     * @return list<Condition>
     */
    public function postFilterConditions(): array
    {
        return array_values(array_filter($this->conditions, fn (Condition $c): bool => ! $c->filterable));
    }

    /**
     * Query parameters that send the filterable native rules upstream.
     *
     * @return array<string, mixed>
     */
    public function conditionQuery(): array
    {
        $query = [];
        foreach ($this->filterableConditions() as $condition) {
            $query += $condition->query($condition->attribute);
        }

        return $query;
    }

    /**
     * Native fields the post-filter reads.
     *
     * @return list<string>
     */
    public function conditionAttributes(): array
    {
        return array_values(array_unique(array_map(fn (Condition $c): string => $c->attribute, $this->conditions)));
    }

    /**
     * Whether a native resource passes the rules tested in PHP.
     *
     * @param  array<string, mixed>  $resource
     */
    public function isVisible(array $resource): bool
    {
        $attributes = is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [];

        foreach ($this->postFilterConditions() as $condition) {
            if (! $condition->matches($attributes)) {
                return false;
            }
        }

        return true;
    }

    public function hasListing(): bool
    {
        return $this->listingPath !== null;
    }

    /**
     * The `include` parameter of a context: each relation's path, and for an image the chain to its file.
     */
    public function include(string $context): string
    {
        return $this->includeOf($this->includes[$context] ?? []);
    }

    /**
     * The query part for a context's includes: empty when it has none.
     *
     * @return array{include?: string}
     */
    public function includeQuery(string $context): array
    {
        return ($include = $this->include($context)) === '' ? [] : ['include' => $include];
    }

    /**
     * The `include` parameter for the named relations. A dotted name (`documents.file`) goes one level
     * deeper: the relation, then a relation of its target type.
     *
     * @param  list<string>  $names
     */
    public function includeOf(array $names): string
    {
        return implode(',', array_map(function (string $name): string {
            return $this->dottedIncludes[$name] ?? $this->relations[$name]->includePath();
        }, $names));
    }

    /**
     * What a localized type's sparse fieldset must carry besides its own attributes: `langcode` on every request
     * (it names the served language), `translations` on item requests only. Nothing for a type that is not localized.
     *
     * @return list<string>
     */
    public function languageAttributes(bool $item = false): array
    {
        return $this->localized ? ['langcode', ...($item ? ['translations'] : [])] : [];
    }

    /**
     * The attribute holding the item's display name.
     */
    public function titleAttribute(): ?string
    {
        return $this->titleAttribute ?? $this->sorts['title'] ?? array_key_first($this->termFields);
    }

    /**
     * The rules of this type's item paths.
     */
    public function itemPath(): ItemPath
    {
        return ItemPath::for($this);
    }

    /**
     * The public URL of an item: the path structure filled with its wildcard values and its alias, or for a
     * type without wildcards its system path. A localized type's non-default language puts `/{language}` outermost.
     *
     * @param  ?string  $language  Ignored for a type that is not localized.
     *
     * @throws \InvalidArgumentException When the path does not fit the structure, or the language is not one the type is served in.
     */
    public function url(string $path, ?string $language = null): string
    {
        $structure = $this->pathStructureFor($language);

        $parts = $this->itemPath()->split($path, $language)
            ?? throw new \InvalidArgumentException("Path [$path] does not fit the path structure [{$structure->routeUri()}] of content type [{$this->key}].");

        $path = $structure->fill([...$parts['wildcards'], 'alias' => $parts['alias']]);

        if ($this->localized && $language !== null) {
            if (! in_array($language, $this->languages, true)) {
                throw new \InvalidArgumentException("Language [$language] is not one content type [{$this->key}] is served in.");
            }

            // The site default stays unprefixed, as Drupal serves it.
            $path = $language === $this->siteLanguage ? $path : $language.'/'.ltrim($path, '/');
        }

        return url($path);
    }
}
