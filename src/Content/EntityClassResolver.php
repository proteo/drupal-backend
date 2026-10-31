<?php

namespace Proteo\DrupalBackend\Content;

use Illuminate\Support\Str;
use Proteo\DrupalBackend\Descriptor\ContentType;

/**
 * Finds the project's Entity subclass for a content type by name, from its entity
 * type and bundle alone: `{namespace}\{EntityType}\{Bundle}` first, then
 * `{namespace}\{Bundle}`. Nothing in the descriptor names the class.
 */
class EntityClassResolver
{
    /** @var array<string, ?class-string> */
    private array $found = [];

    /**
     * @param  string  $namespace  Where the project keeps its Entity subclasses, without a trailing backslash.
     */
    public function __construct(private readonly string $namespace) {}

    /**
     * Where the project keeps its Entity subclasses, without a trailing backslash.
     */
    public function namespace(): string
    {
        return $this->namespace;
    }

    /**
     * The class names looked up, most specific first.
     *
     * @return list<string>
     */
    public function candidates(ContentType $type): array
    {
        $bundle = Str::studly($type->bundle);

        return [
            $this->namespace.'\\'.Str::studly($type->entityType).'\\'.$bundle,
            $this->namespace.'\\'.$bundle,
        ];
    }

    /**
     * The class the project wrote for the content type, whether or not it is a usable Entity.
     *
     * @return ?class-string
     */
    public function find(ContentType $type): ?string
    {
        $key = $type->entityType.'/'.$type->bundle;

        if (! array_key_exists($key, $this->found)) {
            $this->found[$key] = null;

            foreach ($this->candidates($type) as $class) {
                if (class_exists($class)) {
                    $this->found[$key] = $class;

                    break;
                }
            }
        }

        return $this->found[$key];
    }

    /**
     * The class to build the content type's entities with: the project's, or the base Entity.
     *
     * @return class-string<Entity>
     */
    public function for(ContentType $type): string
    {
        $class = $this->find($type);

        return $class !== null && is_a($class, Entity::class, true) ? $class : Entity::class;
    }
}
