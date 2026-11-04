<?php

namespace Proteo\DrupalBackend\Search;

/**
 * A search as the visitor asked for it, with every value checked against what the descriptor allows.
 *
 * The raw values are what the URL holds; the rest is derived from them once: the term as shown and as
 * sent upstream, the tab that exists, the filters that are valid and the order that fits a tab. The
 * transitions return the next request instead of changing this one.
 */
final readonly class SearchRequest
{
    /** The term as shown: trimmed and capped, never altered otherwise. */
    public string $term;

    public SanitisedTerm $sanitised;

    /** The tab that exists: an unknown one falls back to the default. */
    public string $tab;

    public SearchFilters $filters;

    /**
     * @param  array<string, mixed>  $rawFilters
     */
    public function __construct(
        public string $rawTerm,
        public string $rawTab,
        public string $rawSort,
        public array $rawFilters,
        private SearchTabs $tabs,
        private SearchSorts $sorts,
        private SearchFilterSet $filterSet,
        private TermSanitiser $sanitiser,
    ) {
        $this->term = mb_substr(trim($rawTerm), 0, $sanitiser->maxLength());
        $this->sanitised = $sanitiser->sanitise($this->term);
        $this->tab = $tabs->resolve($rawTab);
        $this->filters = $filterSet->validate($rawFilters);
    }

    public function hasTerm(): bool
    {
        return $this->sanitised->isUsable();
    }

    /**
     * A term that arrived through a link is never validated, so this is derived rather than stored.
     */
    public function tooShort(): bool
    {
        return $this->term !== '' && ! $this->hasTerm();
    }

    /**
     * A search needs a usable term or at least one filter.
     */
    public function searched(): bool
    {
        return $this->hasTerm() || $this->filters->isActive();
    }

    public function unknownSort(): bool
    {
        return ! $this->sorts->isKnown($this->rawSort);
    }

    /**
     * The order applied on a tab; one that does not fit it means the tab's default.
     */
    public function sortFor(string $tab): string
    {
        return $this->sorts->resolve($this->rawSort, $tab, $this->hasTerm());
    }

    /**
     * Orders to offer on a tab.
     *
     * @return array<string, string> Name to label.
     */
    public function sortOptions(string $tab): array
    {
        return $this->sorts->options($tab, $this->hasTerm());
    }

    /**
     * This request seen from another tab; nothing else changes.
     */
    public function onTab(string $tab): self
    {
        return $this->with($tab, $this->rawSort, $this->rawFilters);
    }

    /**
     * The visitor picks a tab: the term stays, while filters and an order the new tab does not declare are dropped.
     */
    public function selecting(string $tab): self
    {
        $tab = $this->tabs->resolve($tab);
        $declared = $this->filterSet->parametersOf($tab);
        $filters = $this->rawFilters;

        foreach ($this->filterSet->defaults() as $parameter => $default) {
            if (! in_array($parameter, $declared, true)) {
                $filters[$parameter] = $default;
            }
        }

        $sort = array_key_exists($this->rawSort, $this->sorts->options($tab, $this->hasTerm())) ? $this->rawSort : SearchSorts::RELEVANCE;

        return $this->with($tab, $sort, $filters);
    }

    /**
     * What the pagination and tab links must carry besides their own parameter.
     *
     * @return array<string, string|int>
     */
    public function linkQuery(): array
    {
        $sort = $this->sortFor($this->tab);

        return array_filter([
            'q' => $this->rawTerm,
            'tab' => $this->rawTab,
            ...array_map(fn (string|int|bool $value): string|int => $value === true ? 1 : $value, $this->filters->values),
            'sort' => $sort === SearchSorts::RELEVANCE ? null : $sort,
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function with(string $tab, string $sort, array $filters): self
    {
        return new self($this->rawTerm, $tab, $sort, $filters, $this->tabs, $this->sorts, $this->filterSet, $this->sanitiser);
    }
}
