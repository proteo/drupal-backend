<?php

namespace Proteo\DrupalBackend\Livewire;

use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Proteo\DrupalBackend\Content\ContentFetcher;
use Proteo\DrupalBackend\Descriptor\FilterType;
use Proteo\DrupalBackend\Exceptions\DrupalException;
use Proteo\DrupalBackend\Livewire\Concerns\PaginatesListing;
use Proteo\DrupalBackend\Livewire\Forms\SearchForm;
use Proteo\DrupalBackend\Search\SearchFetcher;
use Proteo\DrupalBackend\Search\SearchFilterSet;
use Proteo\DrupalBackend\Search\SearchRequest;
use Proteo\DrupalBackend\Search\SearchRequests;
use Proteo\DrupalBackend\Search\SearchResults;
use Proteo\DrupalBackend\Search\SearchTabs;
use Psr\SimpleCache\InvalidArgumentException;

/**
 * The advanced search page: term, tabs, results and pagination, all kept in the URL.
 */
class Search extends Component
{
    use PaginatesListing;

    public SearchForm $form;

    /**
     * Raw filter input by URL parameter. The parameters come from the descriptor,
     * so they are aliased in queryString() instead of declared as properties.
     *
     * @var array<string, mixed>
     */
    public array $filters = [];

    #[Url(as: 'tab')]
    public string $tab = '';

    /**
     * Set by a submit for the rest of that request only.
     */
    private bool $switchToFirstNonEmptyTab = false;

    /**
     * @return array<string, array{as: string, history: bool}>
     */
    protected function queryString(): array
    {
        $query = [];

        foreach (app(SearchFilterSet::class)->parameters() as $parameter) {
            // One action can change several filters; they replace the history entry instead of stacking several.
            $query["filters.$parameter"] = ['as' => $parameter, 'history' => false];
        }

        return $query;
    }

    public function mount(SearchRequests $requests): void
    {
        // Every parameter must exist as a property path for its URL alias to be written.
        $this->filters = array_replace($requests->filterDefaults(), $this->filters);

        // The first tab is the default one, so it stays out of the URL.
        $this->tab = $this->request($requests)->tab;
    }

    public function search(SearchRequests $requests): void
    {
        $this->form->validate();
        $this->page = 1;
        $this->tab = $requests->defaultTab();
        $this->switchToFirstNonEmptyTab = true;
    }

    public function updatedFormSort(): void
    {
        $this->page = 1;
    }

    public function clearFilters(SearchRequests $requests): void
    {
        $this->filters = $requests->filterDefaults();
        $this->page = 1;
    }

    public function selectTab(string $tab, SearchRequests $requests): void
    {
        $next = $this->request($requests)->selecting($tab);

        $this->tab = $next->rawTab;
        $this->page = 1;
        $this->filters = $next->rawFilters;
        $this->form->sort = $next->rawSort;
    }

    private function request(SearchRequests $requests): SearchRequest
    {
        return $requests->from($this->form->term, $this->tab, $this->form->sort, $this->filters);
    }

    /**
     * @throws \DateMalformedStringException
     * @throws InvalidArgumentException
     * @throws \JsonException
     */
    public function render(
        SearchFetcher $fetcher,
        ContentFetcher $content,
        SearchRequests $requests,
        SearchTabs $tabs,
        SearchFilterSet $filterSet,
    ): View {
        $request = $this->request($requests);

        $results = null;
        $pages = [];
        $failed = false;

        if ($request->searched()) {
            try {
                [$results, $request] = $this->fetch($fetcher, $tabs, $request);
                $pages = $this->pageLinks($results->listing->hasMore, $request->linkQuery());
            } catch (DrupalException $e) {
                // Visitors get a generic message; the upstream detail goes to the logs.
                report($e);
                $failed = true;
            }
        }

        $activeTab = $results?->tab ?? $request->tab;

        return view()->first(['livewire.search', 'drupal::livewire.search'], [
            'term' => $request->term,
            'highlight' => $request->sanitised->terms,
            'searched' => $request->searched(),
            'hasTerm' => $request->hasTerm(),
            'tooShort' => $request->tooShort(),
            'results' => $results,
            'activeTab' => $activeTab,
            'tabs' => $tabs,
            'visibleTabs' => $results?->visibleTabs() ?? [],
            'active' => $request->filters,
            'filterSet' => $filterSet,
            'sorts' => $request->sortOptions($activeTab),
            'sortOrder' => $request->sortFor($activeTab),
            'unknownSort' => $request->unknownSort(),
            'linkQuery' => $request->linkQuery(),
            'options' => $this->filterOptions($filterSet, $content),
            'pages' => $pages,
            'failed' => $failed,
            'searchUrl' => localized_route('search'),
        ]);
    }

    /**
     * Choices of each `equals` filter by its key; null when they could not be loaded.
     *
     * @return array<string, array<string, string>|null>
     */
    private function filterOptions(SearchFilterSet $filterSet, ContentFetcher $content): array
    {
        $options = [];

        foreach ($filterSet->filters() as $filter) {
            if ($filter->type !== FilterType::Equals) {
                continue;
            }

            try {
                $options[$filter->key] = $content->options($filterSet->optionsOf($filter));
            } catch (DrupalException $e) {
                report($e);
                $options[$filter->key] = null;
            }
        }

        return $options;
    }

    /**
     * @return array{SearchResults, SearchRequest} The results, and the request as it ended up when the visitor was moved to another tab.
     *
     * @throws \DateMalformedStringException
     * @throws InvalidArgumentException
     * @throws \JsonException
     */
    private function fetch(SearchFetcher $fetcher, SearchTabs $tabs, SearchRequest $request): array
    {
        $results = $fetcher->search($request->sanitised, $request->tab, $this->currentPage(), $request->filters, $request->sortFor($request->tab));

        // Only a submit without filters may move the visitor; clicks and pagination keep their tab.
        if ($this->switchToFirstNonEmptyTab && ! $request->filters->isActive() && $results->count($tabs->default()) === 0) {
            $first = $results->firstNonEmptyTab();

            if ($first !== null) {
                $this->tab = $first;
                $request = $request->onTab($first);
                $results = $fetcher->search($request->sanitised, $first, 1, $request->filters, $request->sortFor($first));
            }
        }

        return [$results, $request];
    }
}
