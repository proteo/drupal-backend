<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use PHPUnit\Framework\TestCase;
use Proteo\DrupalBackend\Descriptor\PathCapability;

class PathCapabilityTest extends TestCase
{
    public function test_only_nodes_and_terms_have_a_path_capability(): void
    {
        $this->assertSame(PathCapability::Node, PathCapability::tryFrom('node'));
        $this->assertSame(PathCapability::TaxonomyTerm, PathCapability::tryFrom('taxonomy_term'));
        $this->assertNull(PathCapability::tryFrom('media'));
    }

    public function test_each_capability_has_its_internal_id_key_and_is_found_by_it(): void
    {
        $this->assertSame('nid', PathCapability::Node->internalIdKey());
        $this->assertSame('tid', PathCapability::TaxonomyTerm->internalIdKey());
        $this->assertSame(PathCapability::TaxonomyTerm, PathCapability::forInternalIdKey('tid'));
        $this->assertNull(PathCapability::forInternalIdKey('path'));
    }

    public function test_system_paths_and_their_patterns(): void
    {
        $this->assertSame('/node/84', PathCapability::Node->systemPath(84));
        $this->assertSame('/taxonomy/term/5', PathCapability::TaxonomyTerm->systemPath(5));
        $this->assertSame('node/[1-9][0-9]*', PathCapability::Node->systemPathPattern());
        $this->assertSame('taxonomy/term/[1-9][0-9]*', PathCapability::TaxonomyTerm->systemPathPattern());
    }

    public function test_the_names_read_as_a_list_for_messages(): void
    {
        $this->assertSame('node and taxonomy_term', PathCapability::names());
    }
}
