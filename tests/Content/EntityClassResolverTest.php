<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\EntityClassResolver;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;
use Proteo\DrupalBackend\Tests\Fixtures\BadEntities;
use Proteo\DrupalBackend\Tests\Fixtures\Entities;

class EntityClassResolverTest extends DescriptorTestCase
{
    private function resolver(string $namespace = 'Proteo\\DrupalBackend\\Tests\\Fixtures\\Entities'): EntityClassResolver
    {
        return new EntityClassResolver($namespace);
    }

    public function test_the_class_is_found_by_the_studly_bundle(): void
    {
        $types = $this->descriptor($this->fixture('conference'))->contentTypes;

        $this->assertSame(Entities\Talk::class, $this->resolver()->for($types['talk']));
    }

    public function test_a_class_under_the_entity_type_namespace_is_found(): void
    {
        $types = $this->descriptor($this->fixture('conference'))->contentTypes;

        $this->assertSame(Entities\Media\Slides::class, $this->resolver()->for($types['slides']));
    }

    public function test_the_entity_type_namespace_wins_over_the_plain_bundle_class(): void
    {
        $types = $this->descriptor($this->fixture('conference'))->contentTypes;

        $this->assertSame(Entities\Node\Speaker::class, $this->resolver()->for($types['speaker']));
    }

    public function test_the_base_entity_is_used_when_nothing_is_found(): void
    {
        $types = $this->descriptor($this->fixture('conference'))->contentTypes;

        $this->assertNull($this->resolver()->find($types['workshop']));
        $this->assertSame(Entity::class, $this->resolver()->for($types['workshop']));
        $this->assertSame(Entity::class, $this->resolver('Nowhere\\Content')->for($types['talk']));
    }

    public function test_a_class_that_does_not_extend_entity_is_found_but_not_used(): void
    {
        $types = $this->descriptor($this->fixture('conference'))->contentTypes;
        $resolver = $this->resolver('Proteo\\DrupalBackend\\Tests\\Fixtures\\BadEntities');

        $this->assertSame(BadEntities\Talk::class, $resolver->find($types['talk']));
        $this->assertSame(Entity::class, $resolver->for($types['talk']));
    }

    public function test_the_provider_looks_in_the_app_content_namespace(): void
    {
        $this->assertSame(
            rtrim($this->app->getNamespace(), '\\').'\\Content\\Talk',
            $this->app->make(EntityClassResolver::class)->candidates($this->descriptor($this->fixture('conference'))->contentTypes['talk'])[1],
        );
    }
}
