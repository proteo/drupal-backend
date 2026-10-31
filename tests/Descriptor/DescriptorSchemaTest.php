<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use PHPUnit\Framework\TestCase;
use Proteo\DrupalBackend\Descriptor\DescriptorSchema;

class DescriptorSchemaTest extends TestCase
{
    public function test_the_fixtures_have_no_unknown_keys(): void
    {
        foreach (['conference', 'article'] as $name) {
            $this->assertSame([], DescriptorSchema::unknownKeys(require __DIR__.'/../Fixtures/'.$name.'.php'), $name);
        }
    }

    public function test_a_misspelled_key_is_reported_with_a_suggestion(): void
    {
        $config = require __DIR__.'/../Fixtures/conference.php';
        $config['content_types']['talk']['listing']['per_pge'] = 18;
        $config['content_types']['talk']['per_pge'] = 18;
        $config['search']['term']['mn'] = 2;

        $this->assertSame([
            'content_types.talk.listing.per_pge: unknown key; did you mean [per_page]?',
            'content_types.talk.per_pge: unknown key.',
            'search.term.mn: unknown key; did you mean [min]?',
        ], DescriptorSchema::unknownKeys($config));
    }

    public function test_resource_path_is_unknown_now_that_collection_path_holds_it(): void
    {
        $config = require __DIR__.'/../Fixtures/conference.php';
        $config['content_types']['talk']['resource_path'] = 'node/talk';

        $this->assertStringStartsWith('content_types.talk.resource_path: unknown key', DescriptorSchema::unknownKeys($config)[0] ?? '');
    }

    public function test_user_chosen_names_are_not_unknown(): void
    {
        $config = ['sources' => ['anything' => ['base_url' => 'x']], 'content_types' => ['whatever' => ['fields' => ['any' => ['source' => 'a']]]]];

        $this->assertSame([], DescriptorSchema::unknownKeys($config));
    }

    public function test_sections_list_keys_relative_to_their_table(): void
    {
        $sections = DescriptorSchema::sections();

        $this->assertContains('native_limit', $sections['search']);
        $this->assertContains('term.min', $sections['search']);
        $this->assertContains('cache_flush_webhook.secret', $sections['sources.*']);
        $this->assertContains('fields', $sections['content_types.*']);
        $this->assertContains('listing', $sections['content_types.*']);
        $this->assertContains('per_page', $sections['content_types.*.listing']);
        $this->assertContains('term_fields', $sections['content_types.*.search']);
        $this->assertNotContains('per_page', $sections['content_types.*']);
        $this->assertContains('sources', $sections['']);
        $this->assertContains('type', $sections['content_types.*.search.filters.*']);
        $this->assertNotContains('native_limit', $sections['content_types.*']);
    }
}
