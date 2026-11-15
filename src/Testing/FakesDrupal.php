<?php

namespace Proteo\DrupalBackend\Testing;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Assert;
use Proteo\DrupalBackend\Client\DecoupledRouter;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\EntityDecorator;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\FieldType;
use Proteo\DrupalBackend\Descriptor\Relation;
use Proteo\DrupalBackend\Descriptor\RelationKind;

/**
 * Builds the JSON:API documents Drupal would answer for the project's own
 * descriptor, to feed `Http::fake()`. Every field gets a sample value and
 * every relation one related resource unless the test says otherwise, so a
 * generated entity always maps cleanly.
 *
 * Entities are returned as `[resource, included]` pairs, the shape the
 * collection builders accept.
 */
trait FakesDrupal
{
    private int $fakeSequence = 0;

    /** The locale fakeLocale() set; null until it is called. */
    private ?string $fakedLocale = null;

    protected function drupalDescriptor(): Descriptor
    {
        return app(Descriptor::class);
    }

    /**
     * @param  array<string, mixed>  $values  Field values by frontend name, plus the type's wildcard names (their value in the
     *                                        path, default `<name>-<n>`), `id` and `path` (written under the declared
     *                                        `fields.path` source; null fakes an unaliased item), and `nid` / `tid`
     *                                        when the type declares it (defaults to the fake's sequence number).
     * @param  array<string, mixed>  $related  Relation name to its resources. A content relation takes a list of
     *                                         fakeEntity() pairs, a link relation a list of URLs, an image relation
     *                                         true, null or an array (`id`, `uri`, `alt`, `width`, `height`,
     *                                         `caption`, `styles`), a file relation true, null or an array
     *                                         (`id`, `uri`, `name`, `mime`, `size`). Empty values drop the relation.
     * @param  array<string, mixed>  $attributes  Raw JSON:API attributes, applied last.
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    protected function fakeEntity(string $contentType, array $values = [], array $related = [], array $attributes = []): array
    {
        return $this->buildFakeEntity($this->drupalDescriptor()->contentType($contentType), $values, $related, $attributes, true);
    }

    /**
     * Makes the app serve one of the site's languages: sets the application locale, defaults the `langcode` of faked
     * localized entities to it, and has fakeRouter() expect the language's fetch prefix on a localized type's endpoints.
     *
     * @throws LogicException When localization is disabled or the locale is not a site language.
     */
    protected function fakeLocale(string $locale): void
    {
        $site = $this->drupalDescriptor()->localization;

        if (! $site->enabled) {
            throw new LogicException('Cannot fake a locale: localization is disabled in the descriptor.');
        }

        $locale = strtolower($locale);

        if (! $site->has($locale)) {
            throw new LogicException("Cannot fake locale [$locale]: it is not one of the site languages [".implode(', ', $site->languages).'].');
        }

        app()->setLocale($locale);
        $this->fakedLocale = $locale;
    }

    /**
     * Fakes a whole backend from entities of any type: Decoupled Router answers by matching the requested alias to an
     * entity's path attribute, item requests by id, and anything else is a 404. A bound resource is just another
     * entity (`fakeEntity('topic', ['path' => '/topics/current-conjuncture'])`); leave it out to make it a 404, or
     * append its resource to the main entity's included list to have it reused from the include.
     *
     * @param  array{0: array<string, mixed>, 1: list<array<string, mixed>>}  ...$entities  fakeEntity() pairs.
     */
    protected function fakeRouter(array ...$entities): void
    {
        Http::swap(new Factory);
        Http::fake(function (Request $request) use ($entities) {
            $url = urldecode($request->url());
            $path = (string) parse_url($url, PHP_URL_PATH);

            if (DecoupledRouter::isTranslation($request->url())) {
                $alias = DecoupledRouter::aliasIn($request->url());

                foreach ($entities as [$resource]) {
                    $type = array_find($this->drupalDescriptor()->contentTypes, fn (ContentType $candidate): bool => $candidate->resourceType() === $resource['type']);

                    if ($type !== null && $type->hasAlias() && $this->expectsPrefix($type, $path) && $this->servedInFakedLocale($type, $resource) !== null && data_get($resource['attributes'], $type->pathSource ?? 'path') === $alias) {
                        return Http::response($this->fakeAlias($type->key, $resource['id']));
                    }
                }

                return Http::response(['message' => 'Unable to resolve path.'], 404);
            }

            foreach ($entities as $entity) {
                $type = array_find($this->drupalDescriptor()->contentTypes, fn (ContentType $candidate): bool => $candidate->resourceType() === $entity[0]['type']);

                $served = $type === null ? null : $this->servedInFakedLocale($type, $entity[0]);

                if ($type !== null && $served !== null && $this->expectsPrefix($type, $path) && str_ends_with($path, '/'.$type->collectionPath.'/'.$entity[0]['id'])) {
                    return Http::response($this->fakeItem([$served, $entity[1]]));
                }
            }

            return Http::response(['errors' => [['status' => '404']]], 404);
        });
    }

    /**
     * The resource as the fake backend serves it under fakeLocale(): a localized type only answers in a language its
     * `langcode` or `translations` include (else null), and then with `langcode` set to that language. Anything else,
     * and every request before fakeLocale(), is served as is.
     *
     * `translations` may be keyed by language code or list the codes.
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>|null
     */
    private function servedInFakedLocale(ContentType $type, array $resource): ?array
    {
        if ($this->fakedLocale === null || ! $type->localized) {
            return $resource;
        }

        $translations = [];
        foreach ((array) ($resource['attributes']['translations'] ?? []) as $code => $value) {
            $translations[] = strtolower((string) (is_string($code) ? $code : $value));
        }

        if (! in_array($this->fakedLocale, [strtolower((string) ($resource['attributes']['langcode'] ?? $type->sourceLanguage)), ...$translations], true)) {
            return null;
        }

        $resource['attributes']['langcode'] = $this->fakedLocale;

        return $resource;
    }

    /**
     * Whether a request path carries the fetch prefix a test expects of the type for a locale: the localized type's
     * language prefix (none for its Source's default), nothing for any other type. Always true before fakeLocale().
     */
    private function expectsPrefix(ContentType $type, string $path, ?string $locale = null): bool
    {
        $locale ??= $this->fakedLocale;

        if ($locale === null) {
            return true;
        }

        $source = $this->drupalDescriptor()->source($type->source);
        $root = rtrim((string) parse_url($source->baseUrl, PHP_URL_PATH), '/');
        $prefix = $type->localized ? $source->localization->prefixFor($locale) : '';

        if ($prefix !== '') {
            return str_starts_with($path, $root.'/'.$prefix.'/');
        }

        foreach ($source->localization->nonDefaultLanguages() as $code) {
            if (str_starts_with($path, $root.'/'.$code.'/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Asserts a collection request of the type was recorded in the locale: through the Source's fetch prefix (none
     * for its default language) and with the top-level `filter[langcode]=<locale>`. With null it asserts the request
     * carried neither a language prefix nor a langcode filter.
     */
    protected function assertFetchedInLocale(string $contentType, ?string $locale): void
    {
        $type = $this->drupalDescriptor()->contentType($contentType);
        $locale = $locale === null ? null : strtolower($locale);
        $source = $this->drupalDescriptor()->source($type->source);
        $expected = $locale === null ? 'no language prefix and no filter[langcode]' : sprintf('prefix [%s] and filter[langcode]=%s', $source->localization->prefixFor($locale) ?: '(none)', $locale);

        $seen = [];
        $matched = false;

        foreach (Http::recorded() as [$request]) {
            $path = urldecode((string) parse_url($request->url(), PHP_URL_PATH));

            if (! str_ends_with($path, '/'.$type->collectionPath)) {
                continue;
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $filter = isset($query['filter']['langcode']) ? (string) $query['filter']['langcode'] : null;
            $seen[] = $path.' with '.($filter === null ? 'no filter[langcode]' : "filter[langcode]=$filter");

            // A null locale expects the bare endpoint: the default-language prefix is empty, so none must be present.
            $prefixed = $this->expectsPrefix($type, $path, $locale ?? $source->localization->defaultLanguage);
            $matched = $matched || ($prefixed && $filter === $locale);
        }

        Assert::assertTrue($matched, $seen === []
            ? "No collection request of [$contentType] was recorded; expected $expected."
            : "No collection request of [$contentType] was fetched in locale [".($locale ?? 'null')."]; expected $expected, recorded: ".implode('; ', $seen).'.');
    }

    /**
     * Binds a stand-in for the type's decorator, so a test controls the extras.
     *
     * @param  callable(list<Entity>): array<string, array<string, mixed>>  $extras  By entity id.
     */
    protected function fakeExtras(string $contentType, callable $extras): void
    {
        $class = $this->drupalDescriptor()->contentType($contentType)->decorator
            ?? throw new InvalidArgumentException("Content type [$contentType] declares no decorator.");

        $this->app->bind($class, fn (): EntityDecorator => new class($extras(...)) implements EntityDecorator
        {
            public function __construct(private readonly \Closure $extras) {}

            public function decorate(array $entities): array
            {
                return ($this->extras)($entities);
            }
        });
    }

    /**
     * A single-resource document, as the item endpoint answers.
     *
     * @param  array{0: array<string, mixed>, 1: list<array<string, mixed>>}  $entity
     * @return array<string, mixed>
     */
    protected function fakeItem(array $entity): array
    {
        return ['data' => $entity[0], 'included' => $entity[1]];
    }

    /**
     * A native collection document: no total, a `next` link when there are more pages.
     *
     * @param  int|list<array{0: array<string, mixed>, 1: list<array<string, mixed>>}>  $items  A count to generate, or entities.
     * @return array<string, mixed>
     */
    protected function fakeCollection(string $contentType, int|array $items = 1, bool $hasMore = false): array
    {
        return $this->fakeDocument($this->fakeEntities($contentType, $items), $this->drupalDescriptor()->contentType($contentType), null, $hasMore);
    }

    /**
     * What Decoupled Router answers when an alias resolves to an entity.
     *
     * @return array<string, mixed>
     */
    protected function fakeAlias(string $contentType, string $uuid): array
    {
        $type = $this->drupalDescriptor()->contentType($contentType);

        return DecoupledRouter::answer($type, $this->drupalDescriptor()->source($type->source), $uuid);
    }

    /**
     * @param  int|list<array{0: array<string, mixed>, 1: list<array<string, mixed>>}>  $items
     * @return list<array{0: array<string, mixed>, 1: list<array<string, mixed>>}>
     */
    protected function fakeEntities(string $contentType, int|array $items): array
    {
        return is_int($items)
            ? array_map(fn (): array => $this->fakeEntity($contentType), $items > 0 ? range(1, $items) : [])
            : array_values($items);
    }

    /**
     * @param  list<array{0: array<string, mixed>, 1: list<array<string, mixed>>}>  $entities
     * @return array<string, mixed>
     */
    protected function fakeDocument(array $entities, ContentType $type, ?int $total, bool $hasMore): array
    {
        $included = [];
        foreach ($entities as [, $resources]) {
            foreach ($resources as $resource) {
                $included[$resource['type'].':'.$resource['id']] = $resource;
            }
        }

        return [
            'data' => array_column($entities, 0),
            'included' => array_values($included),
            'meta' => $total === null ? [] : ['count' => $total],
            'links' => $hasMore ? ['next' => ['href' => $this->drupalDescriptor()->source($type->source)->baseUrl.'/next']] : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $related
     * @param  array<string, mixed>  $attributes
     * @param  bool  $withRelations  Whether relations not named in `$related` get a default resource.
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    /**
     * The language a generated alias is composed in: only a type with per-language alias prefixes cares.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function fakeAliasLanguage(ContentType $type, array $attributes): ?string
    {
        return $type->localized && $type->aliasPrefix->isMap() ? ($this->fakedLocale ?? $type->sourceLanguage) : null;
    }

    /**
     * A generated alias of one language written with another language's alias prefix, as Drupal's translated aliases are.
     */
    private function aliasIn(ContentType $type, string $path, string $from, string $to): string
    {
        $old = $type->aliasPrefix->for($from);
        $new = $type->aliasPrefix->for($to);

        if ($old === $new || $old === '' || ! str_starts_with($path, "/$old/")) {
            return $path;
        }

        return '/'.($new === '' ? '' : "$new/").substr($path, strlen($old) + 2);
    }

    private function buildFakeEntity(ContentType $type, array $values, array $related, array $attributes, bool $withRelations): array
    {
        $n = ++$this->fakeSequence;

        $internalId = $type->internalIdSource() === null ? null : $type->internalIdKey();

        foreach (array_diff(array_keys($values), ['id', 'path', $internalId, ...$type->pathStructure->default->wildcards()], array_keys($type->fields)) as $unknown) {
            throw new InvalidArgumentException("Content type [{$type->key}] has no field [$unknown].");
        }
        foreach (array_diff(array_keys($related), array_keys($type->relations)) as $unknown) {
            throw new InvalidArgumentException("Content type [{$type->key}] has no relation [$unknown].");
        }

        $slug = $type->key.'-'.$n;
        if ($type->hasAlias()) {
            // An explicit null fakes an unaliased item; raw attributes still win.
            // Wildcard values sit between the alias prefix and the alias, so a generated path always fits the structure.
            $wildcards = collect($type->pathStructure->default->wildcards())->mapWithKeys(fn (string $name): array => [$name => (string) ($values[$name] ?? $name.'-'.$n)])->all();
            data_set($attributes, $type->pathSource ?? 'path', array_key_exists('path', $values) ? $values['path'] : $type->itemPath()->compose($wildcards, $slug, $this->fakeAliasLanguage($type, $attributes)), false);
        }

        if ($internalId !== null) {
            data_set($attributes, (string) $type->internalIdSource(), array_key_exists($internalId, $values) ? $values[$internalId] : $n, false);
        }

        if ($type->localized) {
            // The served language; raw attributes, applied last, still win (a foreign relation sets its own).
            data_set($attributes, 'langcode', $this->fakedLocale ?? $type->sourceLanguage, false);

            // Translated into every language of its Source unless the test narrows it; a path carries Drupal's prefix.
            $source = $this->drupalDescriptor()->source($type->source);
            $path = $type->hasAlias() ? data_get($attributes, $type->pathSource ?? 'path') : null;
            $served = $this->fakedLocale ?? $type->sourceLanguage;
            data_set($attributes, 'translations', collect($type->languages)->mapWithKeys(function (string $code) use ($source, $path, $type, $served): array {
                $prefix = $source->localization->prefixFor($code);

                return [$code => is_string($path) && $path !== '' ? ['path' => ($prefix === '' ? '' : "/$prefix").$this->aliasIn($type, $path, $served, $code)] : []];
            })->all(), false);
        }

        foreach ($type->fields as $name => $field) {
            // An explicit null leaves the attribute empty instead of getting a sample.
            data_set($attributes, $field->source, array_key_exists($name, $values) ? $values[$name] : $this->sampleValue($name, $field->type, $n), false);
        }

        $resource = [
            'type' => $type->resourceType(),
            'id' => $values['id'] ?? $slug,
            'attributes' => $attributes,
            'relationships' => [],
        ];
        $included = [];

        foreach ($type->relations as $name => $relation) {
            $spec = array_key_exists($name, $related) ? $related[$name] : ($withRelations ? $this->defaultRelated($relation) : null);
            [$linkage, $resources] = $this->relationship($relation, $spec, $n);

            $resource['relationships'][$relation->via] = ['data' => $linkage];
            array_push($included, ...$resources);
        }

        return [$resource, $included];
    }

    private function sampleValue(string $name, FieldType $type, int $n): mixed
    {
        $text = ucfirst(str_replace('_', ' ', $name)).' '.$n;

        return match ($type) {
            FieldType::Html, FieldType::Excerpt => "<p>$text</p>",
            FieldType::Date => '2024-01-01T00:00:00+00:00',
            FieldType::Integer => $n,
            FieldType::Boolean => true,
            FieldType::Object => ['key' => 'value'],
            FieldType::String => $text,
        };
    }

    private function defaultRelated(Relation $relation): mixed
    {
        return match ($relation->kind) {
            RelationKind::Content => [$this->buildFakeEntity($this->drupalDescriptor()->contentType((string) $relation->to), [], [], [], false)],
            RelationKind::Image, RelationKind::File => true,
        };
    }

    /**
     * @return array{0: mixed, 1: list<array<string, mixed>>} The relationship linkage and the resources to include.
     */
    private function relationship(Relation $relation, mixed $spec, int $n): array
    {
        if ($relation->kind === RelationKind::Image) {
            return $this->imageRelationship($relation, $spec, $n);
        }

        if ($relation->kind === RelationKind::File) {
            return $this->fileRelationship($relation, $spec, $n);
        }

        $resources = [];
        $identifiers = [];

        foreach ((array) ($spec ?: []) as $item) {
            [$resource, $nested] = $item;
            array_push($resources, $resource, ...$nested);

            $identifiers[] = ['type' => $resource['type'], 'id' => $resource['id']];
        }

        return [$relation->many ? $identifiers : ($identifiers[0] ?? null), $resources];
    }

    /**
     * The media and file resources behind an image relation; alt text and size travel in the linkage meta.
     *
     * @return array{0: mixed, 1: list<array<string, mixed>>}
     */
    private function imageRelationship(Relation $relation, mixed $spec, int $n): array
    {
        if (! $spec) {
            return [null, []];
        }

        $image = is_array($spec) ? $spec : [];
        $mediaId = $image['id'] ?? "media-$n-{$relation->name}";
        $fileId = 'file-'.$mediaId;
        $field = $relation->imageField ?? 'field_media_image';
        // An explicit null leaves that piece of meta out.
        $meta = array_filter(
            array_intersect_key($image, array_flip(['alt', 'width', 'height'])) + ['alt' => 'Image '.$n, 'width' => 800, 'height' => 600],
            fn (mixed $value): bool => $value !== null,
        );

        $media = [
            'type' => 'media--image',
            'id' => $mediaId,
            'attributes' => isset($image['caption']) ? ['caption' => $image['caption']] : [],
            'relationships' => [$field => ['data' => ['type' => 'file--file', 'id' => $fileId, 'meta' => $meta]]],
        ];
        $file = [
            'type' => 'file--file',
            'id' => $fileId,
            'attributes' => ['uri' => $image['uri'] ?? "/files/$mediaId.jpg", 'image_style_uri' => $image['styles'] ?? []],
        ];

        return [['type' => 'media--image', 'id' => $mediaId], [$media, $file]];
    }

    /**
     * The file resource behind a file relation.
     *
     * @return array{0: mixed, 1: list<array<string, mixed>>}
     */
    private function fileRelationship(Relation $relation, mixed $spec, int $n): array
    {
        if (! $spec) {
            return [null, []];
        }

        $file = is_array($spec) ? $spec : [];
        $id = $file['id'] ?? "file-$n-{$relation->name}";
        $resource = [
            'type' => 'file--file',
            'id' => $id,
            'attributes' => [
                'uri' => $file['uri'] ?? "/files/$id.pdf",
                'filename' => $file['name'] ?? "$id.pdf",
                'filemime' => $file['mime'] ?? 'application/pdf',
                'filesize' => $file['size'] ?? 1024,
            ],
        ];

        return [['type' => 'file--file', 'id' => $id], [$resource]];
    }
}
