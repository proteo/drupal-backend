<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use Proteo\DrupalBackend\Descriptor\Role;

class ContentTypeRulesTest extends DescriptorTestCase
{
    public function test_the_entity_type_decides_the_default_role(): void
    {
        $this->assertSame(Role::Primary, Role::defaultFor('node'));
        $this->assertSame(Role::Facet, Role::defaultFor('taxonomy_term'));
        $this->assertSame(Role::Facet, Role::defaultFor('media'));
    }

    public function test_a_reference_is_optional_even_when_not_declared_so(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['review']['optional'] = false;
        $descriptor = $this->descriptor($config);

        $this->assertTrue($descriptor->contentType('review')->isOptional());
        $this->assertFalse($descriptor->contentType('talk')->isOptional());
    }

    public function test_only_a_served_primary_node_can_have_wildcard_segments(): void
    {
        $descriptor = $this->descriptor($this->fixture('conference'));

        $this->assertTrue($descriptor->contentType('talk')->canHaveWildcardSegments());
        $this->assertFalse($descriptor->contentType('topic')->canHaveWildcardSegments());
        $this->assertFalse($descriptor->contentType('review')->canHaveWildcardSegments());
    }

    public function test_a_type_is_searchable_only_while_search_is_enabled(): void
    {
        $config = $this->fixture('conference');
        $on = $this->descriptor($config);
        $config['search']['enabled'] = false;
        $off = $this->descriptor($config);

        $this->assertTrue($on->isSearchable($on->contentType('talk')));
        $this->assertFalse($on->isSearchable($on->contentType('resource')));
        $this->assertFalse($off->isSearchable($off->contentType('talk')));
        $this->assertTrue($off->contentType('talk')->searchable);
    }

    public function test_with_copies_a_type_changing_only_the_named_values(): void
    {
        $talk = $this->descriptor($this->fixture('conference'))->contentType('talk');

        $copy = $talk->with(perPage: 3, optional: true);

        $this->assertSame([3, true], [$copy->perPage, $copy->optional]);
        $this->assertSame([...get_object_vars($talk), 'perPage' => 3, 'optional' => true], get_object_vars($copy));
        $this->assertNotSame(3, $talk->perPage);

        $this->expectException(\Error::class);
        $talk->with(notAProperty: 1);
    }
}
