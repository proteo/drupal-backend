<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\EntityClassResolver;
use Proteo\DrupalBackend\Descriptor\DescriptorValidator;
use Proteo\DrupalBackend\Descriptor\InvalidDescriptor;
use Proteo\DrupalBackend\Search\Capabilities;

class DescriptorValidationTest extends DescriptorTestCase
{
    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function with(array $config, string $path, mixed $value): array
    {
        Arr::set($config, $path, $value);

        return $config;
    }

    private function assertProblem(string $needle, array $config): void
    {
        $problems = $this->problems($config);

        $this->assertNotEmpty(array_filter($problems, fn (string $p): bool => str_contains($p, $needle)), "No problem mentions [$needle]. Got:\n".implode("\n", $problems));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function assertNoProblem(string $needle, array $config): void
    {
        $this->assertSame([], array_values(array_filter($this->problems($config), fn (string $p): bool => str_contains($p, $needle))));
    }

    public function test_the_conference_fixture_boots(): void
    {
        $this->assertSame([], $this->problems($this->fixture('conference')));
    }

    public function test_the_article_fixture_boots(): void
    {
        $this->assertSame([], $this->problems($this->fixture('article')));
    }

    public function test_two_served_types_cannot_share_the_catch_all_path_structure(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.path_structure', '{alias}');
        $config = $this->with($config, 'content_types.workshop.path_structure', '{alias}');

        $this->assertProblem('content_types.workshop.path_structure: [{alias}] matches the same URLs as [talk], so [workshop] would never be reached.', $config);
    }

    public function test_every_further_catch_all_type_is_reported_against_the_first(): void
    {
        $config = $this->fixture('conference');

        foreach (['talk', 'workshop', 'speaker'] as $key) {
            $config = $this->with($config, "content_types.$key.path_structure", '{alias}');
        }

        $this->assertProblem('[{alias}] matches the same URLs as [talk], so [workshop] would never be reached', $config);
        $this->assertProblem('[{alias}] matches the same URLs as [talk], so [speaker] would never be reached', $config);
    }

    public function test_a_single_catch_all_type_beside_a_page_and_a_reference_is_fine(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.path_structure', '{alias}');
        $reference = array_key_first(array_filter($config['content_types'], fn (array $type): bool => ($type['role'] ?? null) === 'reference'));
        $config = $this->with($config, "content_types.$reference.path_structure", '{alias}');

        // The fixture's page also has the catch-all structure; pages and references register no item route.
        $this->assertSame('{alias}', $config['content_types']['page']['path_structure']);
        $this->assertNoProblem('path_structure', $config);
    }

    public function test_the_blog_fixture_boots(): void
    {
        $this->assertSame([], $this->problems($this->fixture('blog')));
    }

    public function test_two_served_types_with_the_same_literals_conflict(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.workshop.path_structure', 'talk/{alias}');

        $this->assertProblem('content_types.workshop.path_structure: [talk/{alias}] matches the same URLs as [talk]', $config);
    }

    public function test_wildcard_shapes_conflict_whatever_their_names(): void
    {
        $config = $this->with($this->fixture('blog'), 'content_types.series.path_structure', '{topic}/{alias}');

        $this->assertProblem('content_types.series.path_structure: [{topic}/{alias}] matches the same URLs as [post]', $config);
    }

    public function test_shapes_that_differ_in_specificity_are_allowed(): void
    {
        $config = $this->with($this->fixture('blog'), 'content_types.series.path_structure', 'special/{alias}');

        $this->assertNoProblem('path_structure', $config);
    }

    /**
     * @return array<string, array{string, string, string}> Path structure, content type to set it on, expected problem.
     */
    public static function invalidWildcards(): array
    {
        return [
            'unknown type' => ['{nope}/{alias}', 'post', 'wildcard [nope] is not a declared content type'],
            'the type itself' => ['{post}/{alias}', 'post', 'wildcard [post] is the type itself'],
            'repeated' => ['{topic}/{topic}/{alias}', 'post', 'wildcard [topic] is repeated'],
            'a target with wildcards' => ['{post}/{alias}', 'series', 'names a type that has wildcard segments itself'],
            'a target without an alias' => ['{media}/{alias}', 'post', 'wildcard [media] names a [media] type'],
            'a term type' => ['{topic}/{alias}', 'topic', 'only for served Primary node types'],
            'a field name' => ['{title}/{alias}', 'post', 'wildcard [title] is not a declared content type'],
        ];
    }

    #[DataProvider('invalidWildcards')]
    public function test_invalid_wildcards_are_reported(string $structure, string $on, string $message): void
    {
        $config = $this->fixture('blog');
        $config['content_types']['media'] = ['entity_type' => 'media', 'bundle' => 'image'];
        $config = $this->with($config, "content_types.$on.path_structure", $structure);

        $this->assertProblem($message, $config);
    }

    public function test_a_wildcard_cannot_collide_with_a_field_or_relation_of_the_same_type(): void
    {
        $config = $this->fixture('blog');
        $config['content_types']['post']['fields']['topic'] = ['source' => 'field_topic'];

        $this->assertProblem('wildcard [topic] collides with a field, relation or built-in name of [post]', $config);

        $config = $this->fixture('blog');
        $config['content_types']['post']['relations']['topic'] = ['to' => 'topic', 'via' => 'field_topic'];

        $this->assertProblem('wildcard [topic] collides with a field, relation or built-in name of [post]', $config);
    }

    public function test_a_wildcard_cannot_be_a_reserved_route_parameter_name(): void
    {
        $config = $this->with($this->fixture('blog'), 'content_types.post.path_structure', '{contentType}/{alias}');

        $this->assertProblem('[contentType] is a route parameter name and cannot be a wildcard', $config);
    }

    public function test_wildcards_are_only_for_served_primary_node_types(): void
    {
        $config = $this->fixture('blog');
        $config['content_types']['post']['role'] = 'page';

        $this->assertProblem('content_types.post.path_structure: wildcard segments are only for served Primary node types', $config);
    }

    public function test_a_type_with_wildcards_cannot_declare_an_internal_id(): void
    {
        $config = $this->fixture('blog');
        $config['content_types']['post']['fields']['nid'] = ['source' => 'drupal_internal__nid'];

        $this->assertProblem('cannot declare fields.nid or fields.tid', $config);
    }

    public function test_a_wildcard_may_name_a_target_on_another_source(): void
    {
        $this->assertNoProblem('partner', $this->fixture('blog'));
    }

    public function test_a_content_type_key_cannot_be_a_route_parameter_name(): void
    {
        foreach (['alias', 'contentType'] as $key) {
            $config = $this->fixture('conference');
            $config['content_types'][$key] = ['entity_type' => 'taxonomy_term', 'bundle' => 'x', 'fields' => ['path' => ['source' => 'path']]];

            $this->assertProblem("content_types.$key: [$key] is a route parameter name and cannot be a content type key.", $config);
        }
    }

    public function test_the_default_source_must_exist(): void
    {
        $this->assertProblem('default source [nope]', $this->with($this->fixture('conference'), 'default_source', 'nope'));
    }

    public function test_a_content_type_must_use_a_declared_source(): void
    {
        $this->assertProblem('content_types.talk.source: unknown source [elsewhere]', $this->with($this->fixture('conference'), 'content_types.talk.source', 'elsewhere'));
    }

    public function test_flush_cache_also_must_name_declared_sources(): void
    {
        $this->assertProblem('flush_cache.also.sources: unknown source [ghost]', $this->with($this->fixture('conference'), 'sources.reviews.flush_cache', ['also' => ['sources' => ['ghost']]]));
    }

    /**
     * @return list<array{string}>
     */
    public static function builtInNames(): array
    {
        // `path` is a reserved fields entry; see the path tests below.
        return [['id'], ['type'], ['url']];
    }

    #[DataProvider('builtInNames')]
    public function test_a_built_in_name_cannot_be_a_field(string $name): void
    {
        $config = $this->with($this->fixture('conference'), "content_types.talk.fields.$name", ['source' => 'x']);

        $this->assertProblem("fields.$name: [$name] is a built-in name", $config);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function aliasedTypes(): array
    {
        return ['node' => ['talk'], 'taxonomy term' => ['topic']];
    }

    #[DataProvider('aliasedTypes')]
    public function test_a_node_or_term_type_must_declare_its_path_source(string $key): void
    {
        $config = $this->fixture('conference');
        unset($config['content_types'][$key]['fields']['path']);

        $this->assertProblem("content_types.$key.fields.path: required on node and taxonomy_term types; declare the Drupal attribute holding the path alias, e.g. ['source' => 'path'].", $config);
    }

    public function test_a_renamed_path_source_is_accepted_and_kept_out_of_the_fields(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.fields.path', ['source' => 'unaliased_path']);

        $this->assertNoProblem('fields.path', $config);
        $type = $this->descriptor($config)->contentType('talk');
        $this->assertSame('unaliased_path', $type->pathSource);
        $this->assertArrayNotHasKey('path', $type->fields);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unaliasedTypes(): array
    {
        return ['media' => ['slides'], 'paragraph' => ['resource']];
    }

    #[DataProvider('unaliasedTypes')]
    public function test_a_type_without_an_alias_cannot_declare_a_path(string $key): void
    {
        $config = $this->with($this->fixture('conference'), "content_types.$key.fields.path", ['source' => 'path']);

        $this->assertProblem("content_types.$key.fields.path: [", $config);
    }

    public function test_an_empty_path_source_is_a_problem(): void
    {
        $this->assertProblem('content_types.talk.fields.path.source', $this->with($this->fixture('conference'), 'content_types.talk.fields.path', ['source' => '']));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedPathEntries(): array
    {
        return [
            'a type' => [['source' => 'path', 'type' => 'string']],
            'required' => [['source' => 'path', 'required' => true]],
            'a length' => [['source' => 'path', 'length' => 10]],
            'no source' => [[]],
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    #[DataProvider('malformedPathEntries')]
    public function test_the_path_entry_takes_only_a_source(array $entry): void
    {
        $this->expectException(InvalidDescriptor::class);
        $this->expectExceptionMessage('content_types.talk.fields.path');

        $this->descriptor($this->with($this->fixture('conference'), 'content_types.talk.fields.path', $entry));
    }

    public function test_a_node_declares_nid_and_a_term_declares_tid(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.fields.nid', ['source' => 'drupal_internal__nid']);
        $config = $this->with($config, 'content_types.topic.fields.tid', ['source' => 'drupal_internal__tid']);

        $this->assertNoProblem('fields.nid', $config);
        $this->assertNoProblem('fields.tid', $config);
        $descriptor = $this->descriptor($config);
        $this->assertSame('drupal_internal__nid', $descriptor->contentType('talk')->internalIdSource());
        $this->assertSame('drupal_internal__tid', $descriptor->contentType('topic')->internalIdSource());
        $this->assertArrayNotHasKey('nid', $descriptor->contentType('talk')->fields);
        $this->assertNull($descriptor->contentType('speaker')->internalIdSource());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function misplacedInternalIds(): array
    {
        return [
            'nid on a term' => ['topic', 'nid', 'content_types.topic.fields.nid: only node types declare [nid]; [taxonomy_term] declares [tid].'],
            'tid on a node' => ['talk', 'tid', 'content_types.talk.fields.tid: only taxonomy_term types declare [tid]; [node] declares [nid].'],
            'nid on media' => ['slides', 'nid', 'content_types.slides.fields.nid: only node types declare [nid].'],
            'tid on a paragraph' => ['resource', 'tid', 'content_types.resource.fields.tid: only taxonomy_term types declare [tid].'],
        ];
    }

    #[DataProvider('misplacedInternalIds')]
    public function test_an_internal_id_must_fit_the_entity_type(string $key, string $name, string $problem): void
    {
        $config = $this->with($this->fixture('conference'), "content_types.$key.fields.$name", ['source' => 'drupal_internal__'.$name]);

        $this->assertProblem($problem, $config);
        $this->assertNull($this->descriptor($config)->contentType($key)->internalIdSource());
    }

    public function test_an_internal_id_entry_takes_only_a_non_empty_source(): void
    {
        $this->assertProblem('content_types.talk.fields.nid.source', $this->with($this->fixture('conference'), 'content_types.talk.fields.nid', ['source' => '']));

        $this->expectException(InvalidDescriptor::class);
        $this->descriptor($this->with($this->fixture('conference'), 'content_types.talk.fields.nid', ['source' => 'x', 'type' => 'integer']));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function internalIdNames(): array
    {
        return ['nid' => ['nid'], 'tid' => ['tid']];
    }

    #[DataProvider('internalIdNames')]
    public function test_an_internal_id_name_cannot_be_a_relation(string $name): void
    {
        $config = $this->with($this->fixture('conference'), "content_types.talk.relations.$name", ['to' => 'speaker', 'via' => 'speaker']);

        $this->assertProblem("relations.$name: [$name] is a built-in name", $config);
    }

    public function test_path_still_cannot_be_a_relation(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.relations.path', ['to' => 'speaker', 'via' => 'speaker']);

        $this->assertProblem('relations.path: [path] is a built-in name', $config);
    }

    public function test_a_built_in_name_cannot_be_a_relation(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.relations.url', ['to' => 'speaker', 'via' => 'speaker']);

        $this->assertProblem('relations.url: [url] is a built-in name', $config);
    }

    public function test_a_name_cannot_be_both_a_field_and_a_relation(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.fields.speakers', ['source' => 'x']);

        $this->assertProblem('[speakers] is declared as both a field and a relation', $config);
    }

    public function test_a_content_relation_must_point_at_a_content_type(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.relations.speakers.to', 'writer');

        $this->assertProblem('relations.speakers.to: unknown content type [writer]', $config);
    }

    public function test_a_content_relation_needs_a_target(): void
    {
        $config = $this->fixture('conference');
        unset($config['content_types']['talk']['relations']['speakers']['to']);

        $this->assertProblem('relations.speakers.to: unknown content type []', $config);
    }

    public function test_a_value_relation_points_at_no_content_type(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.relations.cover.to', 'speaker');

        $this->assertProblem('relations.cover.to: a image relation points at no content type', $config);
    }

    public function test_only_an_image_relation_has_an_image_field(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.relations.speakers.image_field', 'f');

        $this->assertProblem('relations.speakers.image_field', $config);
    }

    public function test_includes_must_name_relations(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.includes.item', ['speakers', 'ghosts']);

        $this->assertProblem('includes.item: unknown relation [ghosts]', $config);
    }

    public function test_an_equals_filter_needs_a_content_relation_of_its_type(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.search.filters.topic.relation', 'cover');

        $this->assertProblem('filters.topic.relation', $config);
    }

    public function test_an_equals_filter_and_a_year_range_need_a_native_path(): void
    {
        $config = $this->fixture('conference');
        unset($config['content_types']['talk']['search']['filters']['topic']['native_path'], $config['content_types']['talk']['search']['filters']['year']['native_path']);

        $this->assertProblem('filters.topic.native_path', $config);
        $this->assertProblem('filters.year.native_path', $config);
    }

    public function test_a_year_range_needs_a_first_year(): void
    {
        $config = $this->fixture('conference');
        unset($config['content_types']['talk']['search']['filters']['year']['first_year']);

        $this->assertProblem('filters.year.first_year', $config);
    }

    public function test_a_boolean_filter_needs_at_least_one_field(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.search.filters.materials.fields', []);
        $this->assertProblem('filters.materials.fields: a boolean filter needs', $config);
    }

    public function test_a_boolean_without_a_native_path_needs_a_backend_with_index_only_booleans(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.search.filters.materials.fields.recording', []);

        $this->assertSame([], $this->problems($config));
        $this->assertNotEmpty(array_filter($this->problems($config, new Capabilities), fn (string $p): bool => str_contains($p, 'filters.materials.fields.recording.native')));
        $this->assertSame([], array_values(array_filter($this->problems($config, new Capabilities(indexOnlyBooleans: true)), fn (string $p): bool => str_contains($p, 'filters.materials'))));
    }

    /**
     * @return list<array{string}>
     */
    public static function reservedParameters(): array
    {
        return [['q'], ['sort'], ['tab'], ['page']];
    }

    #[DataProvider('reservedParameters')]
    public function test_a_filter_key_cannot_clash_with_a_search_parameter(string $name): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['talk']['search']['filters'][$name] = $config['content_types']['talk']['search']['filters']['topic'];

        $this->assertProblem("filters.$name: [$name] is reserved", $config);
    }

    public function test_a_boolean_parameter_cannot_clash_with_a_search_parameter(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['talk']['search']['filters']['materials']['fields'] = ['page' => ['native' => 'has_slides']];

        $this->assertProblem('filters.materials: [page] is reserved', $config);
    }

    public function test_url_parameters_must_be_unique_within_a_type(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.search.filters.materials.fields', ['year' => ['native' => 'has_slides']]);

        $this->assertProblem('the URL parameter [year] is already used by filter [year]', $config);
    }

    public function test_a_facet_may_declare_filters(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.speaker.search.filters', ['track' => ['type' => 'equals', 'relation' => 'x', 'native_path' => 'x.id']]);

        $this->assertProblem('content_types.speaker.search.filters.track.relation', $config);
        $this->assertNoProblem('content_types.speaker.search.filters: ', $config);
    }

    public function test_seo_must_point_at_fields_or_relations(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.seo.image', 'poster');

        $this->assertProblem('seo.image: unknown field or relation [poster]', $config);
    }

    public function test_an_entity_class_found_by_name_must_extend_the_entity_base(): void
    {
        $descriptor = $this->descriptor($this->fixture('conference'));
        $bad = new EntityClassResolver('Proteo\\DrupalBackend\\Tests\\Fixtures\\BadEntities');
        $good = new EntityClassResolver('Proteo\\DrupalBackend\\Tests\\Fixtures\\Entities');

        $this->assertContains(
            'content_types.talk: [Proteo\\DrupalBackend\\Tests\\Fixtures\\BadEntities\\Talk] is found by name for entity type [node] and bundle [talk], so it must extend '.Entity::class.'.',
            (new DescriptorValidator($bad))->problems($descriptor),
        );
        $this->assertSame([], (new DescriptorValidator($good))->problems($descriptor));
    }

    public function test_only_a_page_has_routes(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.routes', ['x' => '/x']);

        $this->assertProblem('content_types.talk.routes: only a Page has routes', $config);
    }

    public function test_page_slugs_must_be_unique_and_urls_absolute(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['contact'] = ['role' => 'page', 'entity_type' => 'node', 'bundle' => 'contact', 'fields' => ['path' => ['source' => 'path']], 'routes' => ['about' => '/contact', 'team' => 'team']];

        $this->assertProblem('the slug [about] is already used by [page]', $config);
        $this->assertProblem('routes.team: the URL must start with a slash', $config);
    }

    public function test_listing_paths_must_be_unique(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.speaker.listing.path', '/talks');

        $this->assertProblem('listing.path: [/talks] is already used by [talk]', $config);
    }

    public function test_a_page_or_reference_is_never_searchable(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.page.search.enabled', true);
        $this->assertProblem('content_types.page.search.enabled: a page is never searchable', $config);

        $config = $this->with($this->fixture('conference'), 'content_types.review.search.enabled', true);
        $this->assertProblem('content_types.review.search.enabled: a reference is never searchable', $config);
    }

    public function test_the_role_must_fit_the_entity_type(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.role', 'facet');
        $this->assertProblem('content_types.talk.role: a node is a Primary, Page or Reference', $config);

        $config = $this->with($this->fixture('conference'), 'content_types.topic.role', 'primary');
        $this->assertProblem('content_types.topic.role: [taxonomy_term] is not a node', $config);
    }

    public function test_conditions_check_operator_and_value_shape(): void
    {
        $with = fn (array $condition): array => $this->with($this->fixture('conference'), 'content_types.speaker.conditions', [$condition]);

        $this->assertProblem('conditions.0.operator: [LIKE]', $with(['attribute' => 'talk_count', 'operator' => 'LIKE', 'value' => 1]));
        $this->assertProblem('conditions.0.value: [IN] takes a non-empty list', $with(['attribute' => 'a', 'operator' => 'IN', 'value' => 1]));
        $this->assertProblem('conditions.0.value: [IS NULL] takes no value', $with(['attribute' => 'a', 'operator' => 'IS NULL', 'value' => 1]));
        $this->assertProblem('conditions.0.value: [=] takes one scalar value', $with(['attribute' => 'a', 'operator' => '=', 'value' => [1]]));
        $this->assertNoProblem('conditions', $with(['attribute' => 'a', 'operator' => 'NOT IN', 'value' => [1, 2], 'filterable' => true]));
        $this->assertNoProblem('conditions', $with(['attribute' => 'b', 'operator' => 'IS NOT NULL']));
    }

    public function test_a_reference_needs_a_holder_field(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.review.referenced_by', ['talk' => 'nope']);
        $this->assertProblem('content type [talk] has no field [nope]', $config);

        $config = $this->with($this->fixture('conference'), 'content_types.review.referenced_by', []);
        $this->assertProblem('referenced_by: a Reference is fetched through', $config);
    }

    public function test_enabled_search_needs_a_searchable_type(): void
    {
        $config = $this->fixture('conference');
        foreach (['talk', 'workshop', 'topic', 'track'] as $key) {
            $config['content_types'][$key]['search']['enabled'] = false;
        }
        $config['search']['tabs'] = [];

        $this->assertProblem('search: at least one searchable content type is required', $config);
    }

    public function test_several_searchable_primaries_are_valid(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['journal'] = ['entity_type' => 'node', 'bundle' => 'journal', 'fields' => ['path' => ['source' => 'path']]];
        unset($config['search']['tabs']);

        $this->assertSame([], $this->problems($config));
        $this->assertSame(['talk', 'workshop', 'topic', 'track', 'journal'], $this->descriptor($config)->search->tabs);
    }

    public function test_filter_keys_are_unique_across_types(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['journal'] = ['entity_type' => 'node', 'bundle' => 'journal', 'fields' => ['path' => ['source' => 'path']], 'search' => ['filters' => ['year' => ['type' => 'year_range', 'native_path' => 'year', 'first_year' => 2000]]]];
        $config['content_types']['talk']['search']['filters']['year'] = ['type' => 'year_range', 'native_path' => 'year', 'first_year' => 2000];

        $this->assertProblem('filter keys are unique across types', $config);
    }

    public function test_search_is_not_checked_while_it_is_disabled(): void
    {
        $config = $this->with($this->fixture('conference'), 'search.enabled', false);
        $config = $this->with($config, 'content_types.talk.search.enabled', false);

        $this->assertSame([], $this->problems($config));
    }

    public function test_tabs_must_name_content_types(): void
    {
        $this->assertProblem('search.tabs: unknown content type [shoes]', $this->with($this->fixture('conference'), 'search.tabs', ['talk', 'shoes']));
    }

    public function test_tabs_must_be_searchable(): void
    {
        $this->assertProblem('search.tabs: [page] is not searchable', $this->with($this->fixture('conference'), 'search.tabs', ['talk', 'page']));
    }

    public function test_a_tab_is_listed_once(): void
    {
        $this->assertProblem('search.tabs: [talk] is listed twice', $this->with($this->fixture('conference'), 'search.tabs', ['talk', 'talk']));
    }

    public function test_suggestion_quotas_name_content_types(): void
    {
        $this->assertProblem('suggestions.quotas: unknown content type [shoes]', $this->with($this->fixture('conference'), 'search.suggestions.quotas.shoes', 1));
    }

    public function test_every_problem_is_reported_not_only_the_first(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.fields.id', ['source' => 'x']);
        $config = $this->with($config, 'content_types.talk.includes.item', ['ghosts']);

        $this->assertCount(2, $this->problems($config));
    }

    public function test_term_fields_default_to_the_title_attribute(): void
    {
        $descriptor = $this->descriptor($this->fixture('conference'));

        $this->assertSame(['name' => 1], $descriptor->contentType('topic')->termFields);
        $this->assertSame([], $descriptor->contentType('resource')->termFields);
    }

    public function test_a_native_backend_needs_term_fields_on_a_searchable_type(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.search.term_fields', []);

        $this->assertNotEmpty(array_filter($this->problems($config, new Capabilities), fn (string $p): bool => str_contains($p, 'term_fields')));
    }

    public function test_a_backend_with_fulltext_does_not_need_term_fields(): void
    {
        $config = $this->with($this->fixture('conference'), 'content_types.talk.search.term_fields', []);

        $this->assertSame([], $this->problems($config, new Capabilities(fulltext: true)));
    }

    public function test_the_target_of_an_equals_filter_needs_an_title_attribute_even_outside_the_tabs(): void
    {
        $config = $this->fixture('conference');
        $config['search']['tabs'] = ['talk'];
        unset($config['content_types']['topic']['search']['title_attribute']);

        $this->assertProblem('content_types.topic.search.title_attribute: required to offer the choices of filter [topic]', $config);
    }

    public function test_a_facet_in_the_tabs_needs_an_title_attribute(): void
    {
        $config = $this->fixture('conference');
        unset($config['content_types']['speaker']['search']['title_attribute']);

        $this->assertProblem('content_types.speaker.search.title_attribute', $config);
    }

    public function test_the_suggestion_subtitle_must_be_a_content_relation(): void
    {
        $this->assertProblem('suggest_subtitle', $this->with($this->fixture('conference'), 'content_types.talk.search.suggest_subtitle', 'cover'));
    }

    public function test_search_requirements_are_not_checked_while_search_is_off(): void
    {
        $config = $this->with($this->fixture('conference'), 'search.enabled', false);

        $this->assertSame([], $this->problems($config));
    }
}
