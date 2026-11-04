<?php

namespace Proteo\DrupalBackend\Search;

/**
 * Builds a SearchRequest from what the URL carried. It holds the collaborators that decide what is valid,
 * which every request asks of it.
 */
final readonly class SearchRequests
{
    public function __construct(
        public SearchTabs $tabs,
        public SearchSorts $sorts,
        public SearchFilterSet $filterSet,
        public TermSanitiser $sanitiser,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  Raw filter input by URL parameter.
     */
    public function from(string $term, string $tab, string $sort, array $filters): SearchRequest
    {
        return new SearchRequest($term, $tab, $sort, $filters, $this);
    }

    /**
     * Every filter parameter at its empty value.
     *
     * @return array<string, mixed>
     */
    public function filterDefaults(): array
    {
        return $this->filterSet->defaults();
    }

    public function defaultTab(): string
    {
        return $this->tabs->default();
    }
}
