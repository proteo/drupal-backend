<?php

namespace Proteo\DrupalBackend\Content;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Proteo\DrupalBackend\Client\JsonApiDocument;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\Field;
use Proteo\DrupalBackend\Descriptor\FieldType;
use Proteo\DrupalBackend\Descriptor\Relation;
use Proteo\DrupalBackend\Descriptor\RelationKind;
use Proteo\DrupalBackend\Descriptor\Source;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Search\PlainText;
use WeakMap;

/**
 * Turns JSON:API resources into entities as the descriptor declares them.
 *
 * A required field, or the id or path, missing means the upstream data is
 * broken and raises a bad-response failure for the whole page. A broken
 * optional relation is dropped and logged. Text and image preparation
 * happens here, once, using the entity's own Source.
 *
 * Every entity mapped from one document shares that document's Extras. entity(), entities() and
 * entityOrNull() run decorate() once the response is mapped; map() leaves that to the caller.
 */
class ContentMapper
{
    /**
     * @var WeakMap<JsonApiDocument, Extras>
     */
    private WeakMap $extras;

    /**
     * @var WeakMap<JsonApiDocument, string>
     */
    private WeakMap $locales;

    /**
     * @param  string  $appUrl  Origin of this site; a Source's `frontend_url` takes precedence for its own content.
     */
    public function __construct(
        private readonly Descriptor $descriptor,
        private readonly EntityFactory $entities,
        private readonly string $appUrl,
        private readonly ?Container $container = null,
    ) {
        $this->extras = new WeakMap;
        $this->locales = new WeakMap;
    }

    /**
     * Records the locale a document was fetched for; every localized entity mapped from it (related ones too)
     * is flagged foreign when it is served in another language. Without it nothing is.
     */
    public function fetchedFor(JsonApiDocument $document, ?string $locale): void
    {
        if ($locale === null) {
            unset($this->locales[$document]);

            return;
        }

        $this->locales[$document] = $locale;
    }

    public function localeOf(JsonApiDocument $document): ?string
    {
        return $this->locales[$document] ?? null;
    }

    /**
     * Calls each type's decorator once with the entities mapped from the
     * document so far, nested ones included. Exceptions propagate.
     */
    public function decorate(JsonApiDocument $document): void
    {
        $extras = $this->extrasOf($document);

        foreach ($extras->drain() as $type => $entities) {
            $class = $this->descriptor->contentType($type)->decorator;

            if ($class !== null) {
                $extras->put($type, ($this->container ?? Container::getInstance())->make($class)->decorate($entities));
            }
        }
    }

    /**
     * One entity, with its type's decorators run over everything mapped from the document so far.
     *
     * @param  array<string, mixed>  $resource
     * @param  array<string, Entity>  $bound
     *
     * @throws DrupalBadResponse
     */
    public function entity(string $contentType, array $resource, JsonApiDocument $document, array $bound = []): Entity
    {
        $entity = $this->map($contentType, $resource, $document, $bound);
        $this->decorate($document);

        return $entity;
    }

    /**
     * Several resources of one type from one document, decorated once for the whole batch. Keys are kept.
     *
     * @param  array<array-key, array<string, mixed>>  $resources
     * @return Collection<array-key, Entity>
     *
     * @throws DrupalBadResponse
     */
    public function entities(string $contentType, array $resources, JsonApiDocument $document): Collection
    {
        $entities = collect($resources)->map(fn (array $resource): Entity => $this->map($contentType, $resource, $document));
        $this->decorate($document);

        return $entities;
    }

    /**
     * Like entity(), for content that may be missing; see mapOrNull().
     *
     * @param  array<string, mixed>  $resource
     */
    public function entityOrNull(string $contentType, array $resource, JsonApiDocument $document): ?Entity
    {
        $entity = $this->mapOrNull($contentType, $resource, $document);
        $this->decorate($document);

        return $entity;
    }

    /**
     * Maps one resource without decorating. Only for a caller that maps more resources of the same
     * document and decorates it afterwards; everything else wants entity(), entities() or entityOrNull().
     *
     * @param  array<string, mixed>  $resource
     * @param  array<string, Entity>  $bound  Entities the type's wildcard segments resolved to, by wildcard name.
     *
     * @throws DrupalBadResponse
     */
    public function map(string $contentType, array $resource, JsonApiDocument $document, array $bound = []): Entity
    {
        return $this->build($this->descriptor->contentType($contentType), $resource, $document, [], $bound);
    }

    /**
     * Like map(), for content that may be missing: a Reference type, or any
     * type the caller treats as optional, becomes null instead of a failure.
     *
     * @param  array<string, mixed>  $resource
     */
    public function mapOrNull(string $contentType, array $resource, JsonApiDocument $document): ?Entity
    {
        $type = $this->descriptor->contentType($contentType);

        try {
            return $this->build($type, $resource, $document, []);
        } catch (DrupalBadResponse $exception) {
            if (! $type->isOptional()) {
                throw $exception;
            }

            $this->drop($type->key, $exception);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $resource
     * @param  list<string>  $trail  Resources being mapped above this one, which a cyclic relation must not revisit.
     * @param  array<string, Entity>  $bound
     */
    private function build(ContentType $type, array $resource, JsonApiDocument $document, array $trail, array $bound = []): Entity
    {
        $source = $this->descriptor->source($type->source);
        $attributes = is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [];
        $id = $this->nonEmpty($resource['id'] ?? null, 'id', $resource);
        $trail[] = ($resource['type'] ?? $type->resourceType()).':'.$id;

        $values = [];
        foreach ($type->fields as $name => $field) {
            $values[$name] = $this->field($field, $attributes, $resource, $source);
        }

        foreach ($type->relations as $name => $relation) {
            $values[$name] = $this->relation($relation, $resource, $document, $source, $trail);
        }

        $entity = $this->entities->make(
            $type->key,
            $id,
            // Only a type with an alias has a path; a paragraph or media entity has none.
            $type->hasAlias() ? ItemPath::for($type)->read($resource) : null,
            $values,
            $extras = $this->extrasOf($document),
            $this->servedLanguage($attributes),
            $type->localized ? $this->localeOf($document) : null,
            $type->localized && is_array($attributes['translations'] ?? null) ? $attributes['translations'] : [],
        );

        if ($bound !== []) {
            // Kept apart from the values so a wildcard may share its name with a field or relation.
            $extras->bind($type->key, $id, $bound);
        }

        if ($type->decorator !== null) {
            $extras->track($entity);
        }

        return $entity;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function servedLanguage(array $attributes): ?string
    {
        $langcode = $attributes['langcode'] ?? null;

        return is_string($langcode) && $langcode !== '' ? strtolower($langcode) : null;
    }

    private function extrasOf(JsonApiDocument $document): Extras
    {
        return $this->extras[$document] ??= new Extras;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $resource
     */
    private function field(Field $field, array $attributes, array $resource, Source $source): mixed
    {
        $value = data_get($attributes, $field->source);

        if ($field->required) {
            return $this->nonEmpty($value, $field->name, $resource);
        }

        return match ($field->type) {
            FieldType::Html => $this->text($value, $source),
            FieldType::Excerpt => is_string($value) && $value !== '' ? PlainText::excerpt($value, $field->length ?? 200) : null,
            FieldType::Integer => is_numeric($value) ? (int) $value : null,
            FieldType::Boolean => is_bool($value) ? $value : null,
            FieldType::Object => is_array($value) && $value !== [] ? $value : null,
            FieldType::String, FieldType::Date => is_string($value) && $value !== '' ? $value : null,
        };
    }

    /**
     * @param  array<string, mixed>  $resource
     * @param  list<string>  $trail
     */
    private function relation(Relation $relation, array $resource, JsonApiDocument $document, Source $source, array $trail): mixed
    {
        if ($relation->kind === RelationKind::Image) {
            return $this->guarded($relation, fn () => $this->image($relation, $resource, $document, $source), $resource);
        }

        if ($relation->kind === RelationKind::File) {
            return $this->guarded($relation, fn () => $this->file($relation, $resource, $document, $source), $resource);
        }

        $items = [];
        foreach ($document->related($resource, $relation->via) as $related) {
            $item = $this->guarded($relation, fn () => $this->relatedItem($relation, $related, $document, $trail), $resource);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $relation->many ? $items : ($items[0] ?? null);
    }

    /**
     * @param  array<string, mixed>  $related
     * @param  list<string>  $trail
     */
    private function relatedItem(Relation $relation, array $related, JsonApiDocument $document, array $trail): ?Entity
    {
        // A relation that loops back to a resource being mapped stops there.
        if (in_array(($related['type'] ?? '').':'.($related['id'] ?? ''), $trail, true)) {
            return null;
        }

        return $this->build($this->descriptor->contentType((string) $relation->to), $related, $document, $trail);
    }

    /**
     * Runs a relation lookup; a failure drops an optional relation and escapes a required one.
     *
     * @param  callable(): mixed  $resolve
     * @param  array<string, mixed>  $resource
     */
    private function guarded(Relation $relation, callable $resolve, array $resource): mixed
    {
        try {
            return $resolve();
        } catch (DrupalBadResponse $exception) {
            $target = $relation->to === null ? null : $this->descriptor->contentType($relation->to);

            if (! $relation->optional && ($target === null || ! $target->isOptional())) {
                throw $exception;
            }

            $this->drop(($resource['type'] ?? '').'.'.$relation->name, $exception);

            return null;
        }
    }

    /**
     * Resolves a media entity relationship to an Image, or null when absent.
     *
     * @param  array<string, mixed>  $resource
     */
    private function image(Relation $relation, array $resource, JsonApiDocument $document, Source $source): ?Image
    {
        $fileRelationship = $relation->imageField ?? 'field_media_image';
        $media = $document->related($resource, $relation->via)[0] ?? null;
        $file = $media !== null ? ($document->related($media, $fileRelationship)[0] ?? null) : null;

        if ($media === null || $file === null) {
            return null;
        }

        // Alt text and dimensions travel in the relationship's meta, not on the file.
        $meta = $document->relationshipMeta($media, $fileRelationship);
        $fileAttributes = is_array($file['attributes'] ?? null) ? $file['attributes'] : [];
        $caption = $media['attributes']['caption'] ?? null;

        $uri = $fileAttributes['uri'] ?? null;
        if (! is_string($uri) || $uri === '') {
            return null;
        }

        $styles = [];
        $styleDimensions = [];
        foreach (is_array($fileAttributes['image_style_uri'] ?? null) ? $fileAttributes['image_style_uri'] : [] as $name => $style) {
            // With the dimensions module an entry is {width, height, url}; without it, the URL itself.
            $url = is_array($style) ? ($style['url'] ?? null) : $style;

            if (is_string($url) && $url !== '') {
                $styles[$name] = $url;

                $dimensions = is_array($style) ? $this->styleDimensions($style) : null;
                if ($dimensions !== null) {
                    $styleDimensions[$name] = $dimensions;
                }
            }
        }

        return new Image(
            src: $source->baseUrl.$uri,
            alt: isset($meta['alt']) ? (string) $meta['alt'] : null,
            width: isset($meta['width']) ? (int) $meta['width'] : null,
            height: isset($meta['height']) ? (int) $meta['height'] : null,
            caption: is_string($caption) && $caption !== '' ? $this->text($caption, $source) : null,
            styles: $styles,
            styleDimensions: $styleDimensions,
        );
    }

    /**
     * The size of a derivative when the backend reports both sides as positive
     * whole numbers; anything less is treated as unknown, never as an error.
     *
     * @param  array<array-key, mixed>  $style
     * @return array{width: int, height: int}|null
     */
    private function styleDimensions(array $style): ?array
    {
        $width = filter_var($style['width'] ?? null, FILTER_VALIDATE_INT);
        $height = filter_var($style['height'] ?? null, FILTER_VALIDATE_INT);

        return is_int($width) && is_int($height) && $width > 0 && $height > 0
            ? ['width' => $width, 'height' => $height]
            : null;
    }

    /**
     * Resolves the file entity behind a relationship to a File, or null when absent.
     *
     * @param  array<string, mixed>  $resource
     */
    private function file(Relation $relation, array $resource, JsonApiDocument $document, Source $source): ?File
    {
        $attributes = $document->related($resource, $relation->via)[0]['attributes'] ?? null;
        $uri = is_array($attributes) ? ($attributes['uri'] ?? null) : null;

        if (! is_string($uri) || $uri === '') {
            return null;
        }

        return new File(
            url: $source->baseUrl.$uri,
            name: is_string($attributes['filename'] ?? null) && $attributes['filename'] !== '' ? $attributes['filename'] : null,
            mime: is_string($attributes['filemime'] ?? null) && $attributes['filemime'] !== '' ? $attributes['filemime'] : null,
            size: is_numeric($attributes['filesize'] ?? null) ? (int) $attributes['filesize'] : null,
        );
    }

    /**
     * Makes HTML from Drupal usable on this site: links to the backend point
     * at the frontend and relative file paths become absolute backend URLs.
     */
    private function text(mixed $html, Source $source): string
    {
        if (! is_string($html) || $html === '') {
            return '';
        }

        $html = html_entity_decode($html);
        $search = ['href="'.$source->baseUrl];
        $replace = ['href="'.($source->frontendUrl ?? $this->appUrl)];

        // An empty files path would match every attribute.
        if ($source->filesPath !== '') {
            $search[] = '="'.$source->filesPath;
            $replace[] = '="'.$source->baseUrl.$source->filesPath;
        }

        return str_replace($search, $replace, $html);
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    private function nonEmpty(mixed $value, string $field, array $resource): string
    {
        if (! is_string($value) || $value === '') {
            throw new DrupalBadResponse([
                'reason' => 'missing required field',
                'field' => $field,
                'resource' => $resource['type'] ?? null,
            ]);
        }

        return $value;
    }

    private function drop(string $what, DrupalBadResponse $exception): void
    {
        Log::warning('Dropped a broken optional Drupal relation.', ['target' => $what, 'detail' => $exception->context()]);
    }
}
