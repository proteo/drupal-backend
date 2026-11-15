<?php

namespace Proteo\DrupalBackend\Content;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException as InvalidArgument;
use LogicException;
use Proteo\DrupalBackend\Cache\CachedDrupal;
use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\RelationKind;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Psr\SimpleCache\InvalidArgumentException;

/**
 * Fetches any content type the descriptor declares: an item by alias, a
 * page of its listing, the choices for a search filter, or a Reference.
 */
class ContentFetcher
{
    private const int OPTIONS_PER_PAGE = 50;

    private const int OPTIONS_CAP = 200;

    private ?LocalizedDrupal $localized = null;

    private ?WildcardResolver $resolver = null;

    /** The locale fixed by forLocale(); null follows the request. */
    private ?string $locale = null;

    public function __construct(
        private readonly DrupalManager $drupal,
        private readonly Descriptor $descriptor,
        private readonly ContentMapper $content,
    ) {}

    /**
     * A fetcher fixed to one language, for console commands and queued jobs that run outside a request.
     * The language is clamped like the request's: outside the site languages it becomes the default.
     */
    public function forLocale(string $locale): static
    {
        $fetcher = clone $this;
        $fetcher->localized = $fetcher->resolver = null;
        $fetcher->locale = $locale;

        return $fetcher;
    }

    /**
     * @param  array<string, string>  $wildcards  Wildcard name to value; every wildcard of the type's path structure is required.
     *
     * @throws InvalidArgumentException
     * @throws \JsonException
     * @throws DrupalNotFound When the item, or any wildcard's entity, does not exist.
     */
    public function item(string $contentType, string $alias, array $wildcards = []): Entity
    {
        $type = $this->descriptor->contentType($contentType);
        $locale = $this->localized()->locale->for($type);
        $response = $this->localized()->item($type, $alias, $wildcards);

        // Drupal serves another translation rather than refusing; an item not in the locale does not exist there.
        $served = ContentLocale::served($response->data());

        if ($locale !== null && $served !== null && $served !== $locale) {
            throw new DrupalNotFound(['reason' => 'not translated', 'locale' => $locale, 'langcode' => $served]);
        }

        $bound = $this->wildcards()->resolve($type, $wildcards, $response->document);

        return $this->content->entity($contentType, $response->data(), $response->document, $bound);
    }

    /**
     * Fetches in the request's locale, or the one forLocale() fixed, as ContentLocale clamps it.
     */
    private function localized(): LocalizedDrupal
    {
        return $this->localized ??= new LocalizedDrupal(
            fn (ContentType $type, string $prefix): CachedDrupal => $this->drupal->source($type->source, $prefix),
            $this->content,
            new ContentLocale($this->descriptor, $this->locale),
        );
    }

    private function wildcards(): WildcardResolver
    {
        return $this->resolver ??= new WildcardResolver($this->descriptor, $this->content, $this->localized());
    }

    /**
     * One page of the type's listing, optionally narrowed to the items that
     * relate to one entry (e.g. the talks of a speaker). A Facet's entries
     * without Primary items are not worth a row.
     *
     * @return Listing<Entity>
     *
     * @throws InvalidArgumentException
     * @throws InvalidArgument When the narrowing relation is not a content relation of the type.
     */
    public function all(string $contentType, int $page, ?int $limit = null, ?string $relation = null, ?string $uuid = null): Listing
    {
        $type = $this->descriptor->contentType($contentType);
        $limit ??= $type->perPage ?? throw new LogicException("Content type [$contentType] declares no listing.per_page.");

        // Lists are strict (LocalizedDrupal adds the language filter): counts and pages stay exact.
        $query = ['sort' => $type->defaultSort] + $type->conditionQuery();

        if ($relation !== null) {
            $narrow = $type->relations[$relation] ?? null;

            if ($narrow === null || $narrow->kind !== RelationKind::Content || $uuid === null) {
                throw new InvalidArgument("Cannot narrow [$contentType] by [$relation].");
            }

            $query['filter['.$narrow->via.'.id]'] = $uuid;
        }

        $query += $type->includeQuery('listing');

        $response = $this->localized()->collection($type, $query, $limit, $limit * (max(1, $page) - 1));

        $visible = array_filter($response->data(), fn (array $item): bool => $type->isVisible($item));

        return new Listing($this->content->entities($contentType, array_values($visible), $response->document), $response->hasMore);
    }

    /**
     * Choices for a search filter keyed by id: entries that satisfy the type's
     * conditions, sorted by name, at most OPTIONS_CAP of them.
     *
     * @return array<string, string>
     *
     * @throws InvalidArgumentException
     */
    public function options(string $contentType): array
    {
        $type = $this->descriptor->contentType($contentType);
        $field = $type->titleAttribute ?? throw new LogicException("Content type [$contentType] declares no search.title_attribute.");
        $options = [];

        for ($page = 0; count($options) < self::OPTIONS_CAP; $page++) {
            $response = $this->localized()->collection($type, ['sort' => $field] + $type->conditionQuery(), self::OPTIONS_PER_PAGE, self::OPTIONS_PER_PAGE * $page);

            foreach ($response->data() as $item) {
                $id = $item['id'] ?? null;
                $name = $item['attributes'][$field] ?? null;

                if (! is_string($id) || ! is_string($name) || $name === '' || ! $type->isVisible($item)) {
                    continue;
                }

                $options[$id] = html_entity_decode($name);

                if (count($options) >= self::OPTIONS_CAP) {
                    break;
                }
            }

            if (! $response->hasMore) {
                break;
            }
        }

        return collect($options)->sortBy(fn (string $name): string => $name, SORT_NATURAL | SORT_FLAG_CASE)->all();
    }

    /**
     * A Reference is optional decoration, so every failure yields null.
     *
     * @throws InvalidArgumentException
     */
    public function reference(string $contentType, ?string $uuid): ?Entity
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }

        $type = $this->descriptor->contentType($contentType);

        try {
            $response = $this->localized()->find($type, $uuid);
        } catch (DrupalNotFound) {
            return null;
        } catch (DrupalUnavailable|DrupalBadResponse $e) {
            Log::warning('Reference fetch failed.', ['type' => $contentType, 'uuid' => $uuid, 'exception' => $e::class]);

            return null;
        }

        // A malformed Reference is dropped and logged by the mapper.
        return $this->content->entityOrNull($contentType, $response->data(), $response->document);
    }
}
