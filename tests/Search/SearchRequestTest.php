<?php

namespace Proteo\DrupalBackend\Tests\Search;

use Proteo\DrupalBackend\Search\SearchFilterSet;
use Proteo\DrupalBackend\Search\SearchRequest;
use Proteo\DrupalBackend\Search\SearchRequests;
use Proteo\DrupalBackend\Search\SearchSorts;
use Proteo\DrupalBackend\Search\SearchTabs;
use Proteo\DrupalBackend\Search\TermSanitiser;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

/**
 * What the visitor asked for against what the descriptor allows, without Livewire.
 */
class SearchRequestTest extends DescriptorTestCase
{
    private SearchRequests $requests;

    private SearchFilterSet $filterSet;

    protected function setUp(): void
    {
        parent::setUp();

        $descriptor = $this->descriptor($this->fixture('conference'));
        $this->filterSet = new SearchFilterSet($descriptor);
        $this->requests = new SearchRequests(new SearchTabs($descriptor), new SearchSorts($descriptor), $this->filterSet, new TermSanitiser($descriptor->search));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function request(string $term = 'php', string $tab = 'talk', string $sort = 'relevance', array $filters = []): SearchRequest
    {
        return $this->requests->from($term, $tab, $sort, array_replace($this->filterSet->defaults(), $filters));
    }

    public function test_an_unknown_tab_means_the_default_one(): void
    {
        $this->assertSame('talk', $this->request(tab: 'nope')->tab);
        $this->assertSame('workshop', $this->request(tab: 'workshop')->tab);
        $this->assertSame('nope', $this->request(tab: 'nope')->rawTab);
    }

    public function test_the_term_is_shown_trimmed_and_a_short_one_is_flagged(): void
    {
        $request = $this->request(term: '  php  ');

        $this->assertSame('php', $request->term);
        $this->assertTrue($request->hasTerm());
        $this->assertFalse($request->tooShort());
        $this->assertTrue($request->searched());

        $short = $this->request(term: ' a ');
        $this->assertTrue($short->tooShort());
        $this->assertFalse($short->hasTerm());
        $this->assertFalse($short->searched());

        $this->assertFalse($this->request(term: '')->tooShort());
    }

    public function test_a_filter_alone_is_a_search(): void
    {
        $this->assertFalse($this->request(term: '')->searched());
        $this->assertTrue($this->request(term: '', filters: ['slides' => true])->searched());
    }

    public function test_an_order_that_does_not_fit_the_tab_falls_back_to_the_tabs_default(): void
    {
        // Relevance needs a term; `talk` declares sorts, so its first is the default without one.
        $this->assertSame('relevance', $this->request(sort: 'relevance')->sortFor('talk'));
        $this->assertSame('newest', $this->request(term: '', sort: 'relevance')->sortFor('talk'));
        // `soonest` belongs to workshops only, so a talk list falls back to its own first order.
        $this->assertSame('newest', $this->request(sort: 'soonest')->sortFor('talk'));
        $this->assertSame('soonest', $this->request(sort: 'soonest')->sortFor('workshop'));
    }

    public function test_an_order_no_tab_knows_is_unknown(): void
    {
        $this->assertTrue($this->request(sort: 'bogus')->unknownSort());
        $this->assertFalse($this->request(sort: 'soonest')->unknownSort());
        $this->assertSame('relevance', $this->request(sort: 'bogus')->sortFor('talk'));
    }

    public function test_selecting_a_tab_keeps_the_term_and_drops_what_the_tab_does_not_declare(): void
    {
        $request = $this->request(sort: 'newest', filters: ['year' => '2024', 'slides' => true]);

        $workshops = $request->selecting('workshop');

        $this->assertSame('workshop', $workshops->rawTab);
        $this->assertSame('php', $workshops->rawTerm);
        $this->assertSame($this->filterSet->defaults()['year'], $workshops->rawFilters['year']);
        $this->assertSame($this->filterSet->defaults()['slides'], $workshops->rawFilters['slides']);
        // `newest` is a talk order.
        $this->assertSame('relevance', $workshops->rawSort);

        $talks = $request->selecting('talk');

        $this->assertSame('2024', $talks->rawFilters['year']);
        $this->assertTrue($talks->rawFilters['slides']);
        $this->assertSame('newest', $talks->rawSort);
    }

    public function test_selecting_an_unknown_tab_selects_the_default(): void
    {
        $this->assertSame('talk', $this->request(tab: 'workshop')->selecting('nope')->rawTab);
    }

    public function test_the_request_seen_from_another_tab_changes_nothing_else(): void
    {
        $request = $this->request(sort: 'newest', filters: ['year' => '2024']);
        $moved = $request->onTab('workshop');

        $this->assertSame('workshop', $moved->tab);
        $this->assertSame('newest', $moved->rawSort);
        $this->assertSame($request->rawFilters, $moved->rawFilters);
    }

    public function test_the_link_query_carries_the_term_tab_filters_and_a_non_default_order(): void
    {
        $query = $this->request(term: 'php', tab: 'talk', sort: 'newest', filters: ['year' => '2024', 'slides' => true])->linkQuery();

        $this->assertSame('php', $query['q']);
        $this->assertSame('talk', $query['tab']);
        $this->assertSame('newest', $query['sort']);
        $this->assertSame(1, $query['slides']);
        $this->assertSame(2024, (int) $query['year']);

        $this->assertArrayNotHasKey('sort', $this->request(sort: 'relevance')->linkQuery());
        $this->assertArrayNotHasKey('q', $this->request(term: '')->linkQuery());
    }
}
