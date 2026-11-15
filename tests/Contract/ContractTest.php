<?php

namespace Proteo\DrupalBackend\Tests\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Contract\ContractGenerator;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class ContractTest extends DescriptorTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function fixtures(): array
    {
        return ['conference' => ['conference'], 'article' => ['article'], 'blog' => ['blog']];
    }

    private function markdown(array $config): string
    {
        return (new ContractGenerator($this->descriptor($config)))->markdown();
    }

    /**
     * Run with UPDATE_SNAPSHOTS=1 after an intended descriptor or generator change.
     */
    #[DataProvider('fixtures')]
    public function test_matches_the_committed_snapshot(string $fixture): void
    {
        $path = __DIR__."/snapshots/$fixture.md";
        $actual = $this->markdown($this->fixture($fixture));

        if (getenv('UPDATE_SNAPSHOTS') === '1') {
            file_put_contents($path, $actual);
        }

        $this->assertSame(file_get_contents($path), $actual);
    }

    /**
     * The conference fixture served in en (default), es and pt-br, with talk localized.
     *
     * @return array<string, mixed>
     */
    private function localizedConference(): array
    {
        return array_replace_recursive($this->fixture('conference'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
            'content_types' => ['talk' => ['localization' => true]],
        ]);
    }

    public function test_a_localized_descriptor_matches_the_committed_snapshot(): void
    {
        $path = __DIR__.'/snapshots/conference-localized.md';
        $actual = $this->markdown($this->localizedConference());

        if (getenv('UPDATE_SNAPSHOTS') === '1') {
            file_put_contents($path, $actual);
        }

        $this->assertSame(file_get_contents($path), $actual);
    }

    public function test_localization_adds_lines_for_the_localized_source_and_type_only(): void
    {
        $markdown = $this->markdown($this->localizedConference());
        [$before, $topic] = explode('## Content type `topic`', $markdown, 2);

        $this->assertStringContainsString('Modules `language`, `content_translation`, `path` and `path_alias`', $markdown);
        $this->assertStringContainsString('`/en` is a 404', $markdown);
        $this->assertStringContainsString('Configured languages are exactly `en`, `es`, `pt-br`', $markdown);
        $this->assertStringContainsString('lists every translation including the original', $markdown);
        $this->assertStringContainsString('/<prefix>/router/translate-path?path=<alias without prefix>', $markdown);

        // topic is not localized, so its section (up to the next one) has none of it.
        $this->assertStringNotContainsString('translations', explode("\n## ", $topic, 2)[0]);
        $this->assertStringContainsString('Translatable: the bundle `talk`', $before);
    }

    public function test_a_descriptor_without_localization_has_no_language_lines(): void
    {
        foreach (['conference', 'article', 'blog'] as $fixture) {
            $markdown = $this->markdown($this->fixture($fixture));

            $this->assertStringNotContainsString('content_translation', $markdown);
            $this->assertStringNotContainsString('translations', $markdown);
        }
    }

    public function test_a_monolingual_source_gets_no_language_lines_even_when_the_site_is_localized(): void
    {
        $config = $this->localizedConference();
        $config['sources']['default']['localization'] = false;
        $config['sources']['reviews']['localization'] = false;
        $config['content_types']['talk']['localization'] = false;

        $this->assertStringNotContainsString('content_translation', $this->markdown($config));
    }

    public function test_wildcard_types_and_the_types_they_bind_get_a_contract_line(): void
    {
        $markdown = $this->markdown($this->fixture('blog'));

        $this->assertStringContainsString('Path structure `{topic}/{alias}`: item aliases must be `/<alias_prefix>/<topic>/<alias>` (here `/<topic>/<alias>`)', $markdown);
        $this->assertStringContainsString('(here `/guides/<topic>/<series>/<alias>`)', $markdown);
        $this->assertStringContainsString('Bound by `post` through `{topic}`', $markdown);
        $this->assertStringContainsString('Bound by `guide` through `{series}`', $markdown);
    }

    public function test_a_type_with_a_per_language_structure_says_the_public_structure_may_differ(): void
    {
        $config = $this->fixture('blog');
        $this->assertStringNotContainsString('may differ per language', $this->markdown($config));

        $config['localization'] = ['enabled' => true, 'languages' => ['en', 'es'], 'default_language' => 'en'];
        $config['content_types']['guide']['localization'] = true;
        $config['content_types']['guide']['path_structure'] = ['en' => 'guide/{topic}/{series}/{alias}', 'es' => 'guia/{topic}/{series}/{alias}'];

        $markdown = $this->markdown($config);

        $this->assertStringContainsString('Path structure `guide/{topic}/{series}/{alias}`', $markdown);
        $this->assertStringContainsString('The public structure may differ per language; Drupal only needs the alias prefix and the wildcard values.', $markdown);
    }

    public function test_the_payload_is_described_as_the_changes_envelope(): void
    {
        $markdown = $this->markdown($this->fixture('conference'));

        $this->assertStringContainsString('Payload v2: `{"changes": [{"event"', $markdown);
    }

    public function test_a_descriptor_change_changes_the_contract(): void
    {
        $config = $this->fixture('conference');
        $before = $this->markdown($config);

        $config['content_types']['talk']['search']['filters']['topic']['native_path'] = 'renamed.id';

        $this->assertNotSame($before, $this->markdown($config));
    }

    public function test_hooks_cover_entity_types_behind_image_relations(): void
    {
        $markdown = $this->markdown($this->fixture('conference'));

        $this->assertStringContainsString('`file`, `media`, `node`, `paragraph`, `taxonomy_term`', $markdown);
    }

    public function test_search_requirements_are_left_out_when_search_is_off(): void
    {
        $config = $this->fixture('conference');
        $config['search']['enabled'] = false;

        $this->assertStringNotContainsString('Search API', $this->markdown($config));
    }

    public function test_aliased_types_name_their_path_attribute_and_how_unaliased_items_fail(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['talk']['fields']['path'] = ['source' => 'talk_path'];

        $markdown = $this->markdown($config);

        $this->assertStringContainsString("## Content type `talk`\n\n- Role: primary, Source `default`\n- Resource type `node--talk` at `node/talk`\n- [ ] Path: attribute `talk_path` (string alias, or core's `{alias, pid, langcode}` object). Required.\n- Items without an alias fail with a bad response; declare `fields.nid` / `fields.tid` and expose `drupal_internal__nid` / `__tid` to serve them at their system path.", $markdown);
    }

    public function test_a_declared_internal_id_is_listed_instead_of_the_failure_note(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['talk']['fields']['nid'] = ['source' => 'drupal_internal__nid'];
        $config['content_types']['topic']['fields']['tid'] = ['source' => 'meta.tid'];

        $markdown = $this->markdown($config);

        $this->assertStringContainsString("- [ ] Path: attribute `path` (string alias, or core's `{alias, pid, langcode}` object). Required.\n- [ ] Internal id: attribute `drupal_internal__nid` (`drupal_internal__nid` / `__tid` exposed). Items without an alias are served at their system path.", $markdown);
        $this->assertStringContainsString('- [ ] Internal id: attribute `meta.tid`', $markdown);
    }

    public function test_types_without_an_alias_have_no_path_lines(): void
    {
        $markdown = $this->markdown($this->fixture('conference'));
        $section = substr($markdown, strpos($markdown, '## Content type `slides`'));
        $section = substr($section, 0, strpos($section, '## Content type `resource`'));

        $this->assertStringNotContainsString('Path:', $section);
        $this->assertStringNotContainsString('without an alias', $section);
    }

    public function test_the_command_prints_the_contract(): void
    {
        $this->app->instance(Descriptor::class, $this->descriptor($this->fixture('conference')));

        $this->artisan('drupal:contract')->expectsOutputToContain('# Drupal contract')->assertSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    private function withDestination(): array
    {
        $config = $this->fixture('conference');
        $config['destinations'] = ['submissions' => [
            'source' => 'default',
            'auth' => ['type' => 'basic', 'username' => 'secret-user', 'password' => 'secret-pass'],
        ]];

        return $config;
    }

    public function test_destinations_are_described_without_credentials(): void
    {
        $markdown = $this->markdown($this->withDestination());

        $this->assertStringContainsString("## Destinations\n\n### `submissions`", $markdown);
        $this->assertStringContainsString('- Auth: basic', $markdown);
        $this->assertStringContainsString('HTTP Basic Authentication (core)', $markdown);
        $this->assertStringContainsString('JSON:API in read-write mode (not verifiable by drupal:validate)', $markdown);
        $this->assertStringContainsString('Cron runs', $markdown);
        $this->assertStringNotContainsString('secret-user', $markdown);
        $this->assertStringNotContainsString('secret-pass', $markdown);
    }

    public function test_without_destinations_the_contract_has_no_write_requirements(): void
    {
        $markdown = $this->markdown($this->fixture('conference'));

        $this->assertStringNotContainsString('## Destinations', $markdown);
        $this->assertStringNotContainsString('HTTP Basic', $markdown);
    }
}
