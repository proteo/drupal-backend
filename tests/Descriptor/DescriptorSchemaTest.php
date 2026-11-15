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

    public function test_localization_is_known_at_the_root_and_on_sources_types_and_destinations(): void
    {
        $config = [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es'], 'default_language' => 'en'],
            'sources' => ['main' => ['localization' => ['languages' => ['en'], 'default_language' => 'en']]],
            'content_types' => ['article' => ['localization' => true]],
            'destinations' => ['up' => ['localization' => ['languages' => ['en']]]],
        ];

        $this->assertSame([], DescriptorSchema::unknownKeys($config));
        $this->assertSame([], DescriptorSchema::unknownKeys([...$config, 'sources' => ['main' => ['localization' => false]]]));
    }

    public function test_a_misspelled_localization_key_is_reported_at_every_level(): void
    {
        $config = [
            'localization' => ['enable' => true],
            'sources' => ['main' => ['localization' => ['language' => ['en']]]],
            'destinations' => ['up' => ['localization' => ['default_language' => 'en']]],
        ];

        $this->assertSame([
            'localization.enable: unknown key; did you mean [enabled]?',
            'sources.main.localization.language: unknown key; did you mean [languages]?',
            'destinations.up.localization.default_language: unknown key.',
        ], DescriptorSchema::unknownKeys($config));
    }
}
