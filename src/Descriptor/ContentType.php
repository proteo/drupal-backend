<?php

namespace Proteo\DrupalBackend\Descriptor;

use Proteo\DrupalBackend\Content\SystemPath;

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
     * @param  array<string, string>  $routes  Page slug to URL.
     * @param  array{item?: string, index?: string}  $views
     * @param  array<string, string>  $dottedIncludes  Dotted include entries (`documents.file`) to their expanded path.
     * @param  ?class-string  $decorator  Optional EntityDecorator adding extras to the type's entities.
     * @param  ?string  $suggestSubtitle  Content relation whose first entry's name is shown beside a search suggestion.
     * @param  bool  $served  Whether the item and listing routes exist: a node or term has an alias; any other entity type opts in with `path_structure` or `listing.path`.
     * @param  ?string  $pathSource  Dot path into `attributes` holding the path alias, from the reserved `fields.path` entry.
     * @param  array<string, string>  $internalIdSources  The reserved `fields.nid` / `fields.tid` entries as declared, to their dot path.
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
    ) {}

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
        return $this->entityType === 'node' || $this->entityType === 'taxonomy_term';
    }

    /**
     * The reserved `fields` entry naming Drupal's internal id for this entity type: `nid` or `tid`.
     */
    public function internalIdKey(): ?string
    {
        return match ($this->entityType) {
            'node' => 'nid',
            'taxonomy_term' => 'tid',
            default => null,
        };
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
     * The attribute holding the item's display name.
     */
    public function titleAttribute(): ?string
    {
        return $this->titleAttribute ?? $this->sorts['title'] ?? array_key_first($this->termFields);
    }

    /**
     * Splits a stored Drupal path into the wildcard values and the alias: strips the alias prefix, takes the
     * first N segments as wildcard values and the rest as the alias.
     *
     * @return array{wildcards: array<string, string>, alias: string}|null Null when the path does not fit the path structure.
     */
    public function splitPath(string $path): ?array
    {
        $alias = ltrim($path, '/');
        $names = $this->pathStructure->wildcards();

        // A system path never carries the alias prefix.
        if ($this->aliasPrefix !== '' && ! SystemPath::matches($alias)) {
            if (! str_starts_with($alias, $this->aliasPrefix.'/')) {
                return $names === [] ? ['wildcards' => [], 'alias' => $alias] : null;
            }
            $alias = substr($alias, strlen($this->aliasPrefix) + 1);
        }

        if ($names === []) {
            return ['wildcards' => [], 'alias' => $alias];
        }

        // Wildcard types have no system-path variant.
        $segments = explode('/', $alias);
        if (SystemPath::matches($alias) || count($segments) <= count($names) || in_array('', $segments, true)) {
            return null;
        }

        $values = array_combine($names, array_slice($segments, 0, count($names)));

        return ['wildcards' => $values, 'alias' => implode('/', array_slice($segments, count($names)))];
    }

    /**
     * The public URL of an item: the path structure filled with its wildcard values and its alias, or for a
     * type without wildcards its system path.
     */
    public function url(string $path): string
    {
        $parts = $this->splitPath($path)
            ?? throw new \InvalidArgumentException("Path [$path] does not fit the path structure [{$this->pathStructure->routeUri()}] of content type [{$this->key}].");

        return url($this->pathStructure->fill([...$parts['wildcards'], 'alias' => $parts['alias']]));
    }
}
