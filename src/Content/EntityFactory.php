<?php

namespace Proteo\DrupalBackend\Content;

use Proteo\DrupalBackend\Descriptor\Descriptor;

/**
 * Builds entities, using the project's subclass when there is one for the content type.
 */
class EntityFactory
{
    public function __construct(private readonly Descriptor $descriptor, private readonly ?EntityClassResolver $classes = null) {}

    /**
     * @param  array<string, mixed>  $values
     */
    public function make(string $contentType, string $id, ?string $path, array $values = [], ?Extras $extras = null, ?string $language = null, ?string $fetchLocale = null, array $translations = []): Entity
    {
        $type = $this->descriptor->contentType($contentType);
        $class = $this->classes?->for($type) ?? Entity::class;

        return new $class($type, $id, $path, $values, $extras ?? new Extras, $language, $fetchLocale, $translations);
    }
}
