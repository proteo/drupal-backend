<?php

namespace Proteo\DrupalBackend\Search;

/**
 * Builds a SearchRequest from what the URL carried, with the collaborators that decide what is valid.
 */
final readonly class SearchRequests
{
    public function __construct(
        private SearchTabs $tabs,
        private SearchSorts $sorts,
        private SearchFilterSet $filterSet,
        private TermSanitiser $sanitiser,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  Raw filter input by URL parameter.
     */
    public function from(string $term, string $tab, string $sort, array $filters): SearchRequest
    {
        return new SearchRequest($term, $tab, $sort, $filters, $this->tabs, $this->sorts, $this->filterSet, $this->sanitiser);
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
