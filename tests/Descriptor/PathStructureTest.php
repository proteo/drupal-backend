<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use PHPUnit\Framework\TestCase;
use Proteo\DrupalBackend\Descriptor\PathStructure;

class PathStructureTest extends TestCase
{
    public function test_surrounding_slashes_are_trimmed(): void
    {
        $this->assertSame('book/{alias}', PathStructure::parse('/book/{alias}/', 'x')->routeUri());
    }

    public function test_the_default_is_the_key_as_a_literal(): void
    {
        $this->assertSame('review/{alias}', PathStructure::default('review')->routeUri());
    }

    public function test_alias_alone_is_the_catch_all(): void
    {
        $this->assertTrue(PathStructure::parse('{alias}', 'x')->isCatchAll());
        $this->assertFalse(PathStructure::parse('book/{alias}', 'x')->isCatchAll());
    }

    public function test_wildcards_are_listed_in_order_without_the_alias(): void
    {
        $structure = PathStructure::parse('guide/{topic}/{category}/{alias}', 'x');

        $this->assertSame(['topic', 'category'], $structure->wildcards());
        $this->assertSame([], PathStructure::parse('book/{alias}', 'x')->wildcards());
    }

    public function test_fill_keeps_literals_and_substitutes_placeholders(): void
    {
        $structure = PathStructure::parse('guide/{topic}/{alias}', 'x');

        $this->assertSame('guide/php/dune', $structure->fill(['topic' => 'php', 'alias' => 'dune']));
        $this->assertSame('dune', PathStructure::parse('{alias}', 'x')->fill(['alias' => 'dune']));
    }
}
