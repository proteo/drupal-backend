<?php

namespace Proteo\DrupalBackend\Tests\Search;

use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Search\NativeProbe;
use Proteo\DrupalBackend\Search\NativeQueries;
use Proteo\DrupalBackend\Search\SanitisedTerm;
use Proteo\DrupalBackend\Search\SearchFilters;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

/**
 * The probes of a live check are the queries a search sends, reduced to one path each.
 */
class NativeQueriesProbeTest extends DescriptorTestCase
{
    /**
     * @param  array<string, mixed>  $patch
     */
    private function queries(array $patch = []): array
    {
        $descriptor = $this->descriptor(array_replace_recursive($this->fixture('conference'), $patch));

        return [new NativeQueries($descriptor->search), $descriptor->contentType('talk')];
    }

    /**
     * @return array<string, NativeProbe>
     */
    private function byCheck(NativeQueries $queries, ContentType $type): array
    {
        $probes = [];

        foreach ($queries->probes($type) as $probe) {
            $probes[$probe->check] = $probe;
        }

        return $probes;
    }

    public function test_a_type_is_probed_for_its_terms_filters_sorts_and_conditions(): void
    {
        [$queries, $talk] = $this->queries(['content_types' => ['talk' => ['conditions' => [['attribute' => 'status', 'operator' => '=', 'value' => 1, 'filterable' => true]]]]]);

        $probes = $this->byCheck($queries, $talk);

        $this->assertSame(['filter[probe][condition][path]' => 'title', 'filter[probe][condition][operator]' => 'CONTAINS', 'filter[probe][condition][value]' => 'a'], $probes['Native `CONTAINS` on `title`']->query);
        $this->assertSame('Expose `title` for filtering', $probes['Native `CONTAINS` on `title`']->hint);
        $this->assertSame(['filter[probe][condition][path]' => 'topic.id', 'filter[probe][condition][operator]' => 'IS NOT NULL'], $probes['Native filter `topic.id`']->query);
        $this->assertSame(['sort' => '-created'], $probes['Native sort `-created`']->query);
        $this->assertArrayHasKey('Native condition on `status`', $probes);
        $this->assertArrayHasKey('Native filter `has_slides`', $probes);
    }

    public function test_a_sort_shared_by_two_names_is_probed_once(): void
    {
        [$queries, $talk] = $this->queries(['content_types' => ['talk' => ['search' => ['sorts' => ['newest' => '-created', 'latest' => '-created']]]]]);

        $this->assertCount(1, array_filter($queries->probes($talk), fn (NativeProbe $probe): bool => $probe->check === 'Native sort `-created`'));
    }

    public function test_a_boolean_probe_is_the_query_a_checked_box_sends(): void
    {
        foreach ([false, true] as $present) {
            [$queries, $talk] = $this->queries(['content_types' => ['talk' => ['search' => ['filters' => ['materials' => ['fields' => ['slides' => ['native' => 'has_slides', 'present' => $present]]]]]]]]);

            $sent = $queries->native($talk, new SanitisedTerm, new SearchFilters(['slides' => true]), true, null)->query;
            $probe = $this->byCheck($queries, $talk)['Native filter `has_slides`']->query;

            // The probe names its condition `probe`; the search names it after the parameter.
            $renamed = [];
            foreach ($probe as $key => $value) {
                $renamed[str_replace('[probe]', '[slides]', $key)] = $value;
            }

            $this->assertSame($renamed, array_intersect_key($sent, $renamed), $present ? 'present field' : 'equality');
        }
    }
}
