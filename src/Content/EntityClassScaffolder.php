<?php

namespace Proteo\DrupalBackend\Content;

use Illuminate\Support\Str;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\Field;
use Proteo\DrupalBackend\Descriptor\FieldType;
use Proteo\DrupalBackend\Descriptor\Relation;
use Proteo\DrupalBackend\Descriptor\RelationKind;

/**
 * Writes the starting source of an Entity class from the fields and relations a content type declares.
 *
 * Fields with a clear reading get live methods; relations and booleans are written commented out,
 * because the right return type depends on classes the project may not have yet.
 */
class EntityClassScaffolder
{
    /** Names PHP refuses for a class, or that would shadow the `Entity` it extends. */
    private const array UNUSABLE_NAMES = [
        'Entity', 'Array', 'Callable', 'Bool', 'Enum', 'False', 'Float', 'Int', 'Iterable', 'List', 'Match',
        'Mixed', 'Never', 'Null', 'Object', 'Parent', 'Self', 'Static', 'String', 'True', 'Void',
    ];

    public function __construct(
        private readonly Descriptor $descriptor,
        private readonly EntityClassResolver $resolver,
    ) {}

    /**
     * Whether the bundle can be a class name.
     */
    public function canScaffold(ContentType $type): bool
    {
        $name = Str::studly($type->bundle);

        return preg_match('/^[A-Z][A-Za-z0-9]*$/', $name) === 1 && ! in_array($name, self::UNUSABLE_NAMES, true);
    }

    /**
     * The class to generate. The first declared type with a bundle name takes `{namespace}\{Bundle}`;
     * a later one with the same bundle goes under its entity type, so the resolver never hands one
     * type's class to the other.
     *
     * @return class-string
     */
    public function targetClass(ContentType $type): string
    {
        [$nested, $bare] = $this->resolver->candidates($type);

        return $this->ownsBareName($type) ? $bare : $nested;
    }

    /**
     * The classes that already serve the type if they exist, in resolver order.
     *
     * @return list<class-string>
     */
    public function existingCandidates(ContentType $type): array
    {
        [$nested, $bare] = $this->resolver->candidates($type);

        return $this->ownsBareName($type) ? [$nested, $bare] : [$nested];
    }

    public function source(ContentType $type, string $class): string
    {
        $namespace = Str::beforeLast($class, '\\');
        $short = Str::afterLast($class, '\\');

        $live = [];
        $commented = [];
        $imports = [Entity::class];
        $taken = [];

        foreach ($type->fields as $field) {
            $method = $this->liveMethod($field, $imports);
            $commentedMethod = $method === null ? $this->commentedFieldMethod($field) : null;
            $name = $method['name'] ?? $commentedMethod['name'] ?? null;

            if ($name === null || isset($taken[$name]) || method_exists(Entity::class, $name)) {
                continue;
            }

            $taken[$name] = true;

            if ($method !== null) {
                $live[] = $method['code'];
            } else {
                $commented[] = $commentedMethod['code'];
            }
        }

        foreach ($type->relations as $relation) {
            $method = $this->relationMethod($relation);

            if (isset($taken[$method['name']]) || method_exists(Entity::class, $method['name'])) {
                continue;
            }

            $taken[$method['name']] = true;
            $commented[] = $method['code'];
        }

        $imports = array_values(array_unique($imports));
        sort($imports);

        $body = implode("\n\n", $live);

        if ($commented !== []) {
            $block = "Uncomment what you need. Return types are a guess from the descriptor.\n\n".implode("\n\n", $commented);
            $body .= ($body === '' ? '' : "\n\n").$this->comment($block);
        }

        $uses = implode("\n", array_map(fn (string $import): string => "use $import;", $imports));
        $body = $body === '' ? '' : $this->indent($body)."\n";

        return <<<PHP
        <?php

        namespace $namespace;

        $uses

        /**
         * Entity class for the `$type->key` content type ($type->entityType/$type->bundle).
         */
        final readonly class $short extends Entity
        {
        $body}

        PHP;
    }

    private function ownsBareName(ContentType $type): bool
    {
        $bundle = Str::studly($type->bundle);

        foreach ($this->descriptor->contentTypes as $other) {
            if (Str::studly($other->bundle) === $bundle) {
                return $other->key === $type->key;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $imports  Collects the classes the method needs.
     * @return ?array{name: string, code: string}
     */
    private function liveMethod(Field $field, array &$imports): ?array
    {
        $property = var_export($field->name, true);

        if ($field->name === 'title' && $field->type === FieldType::String) {
            return ['name' => 'title', 'code' => <<<'PHP'
            public function title(): string
            {
                return html_entity_decode($this->get('title') ?? '');
            }
            PHP];
        }

        if ($field->type === FieldType::Excerpt) {
            $imports[] = 'Proteo\DrupalBackend\Search\PlainText';
            $name = 'plain'.Str::studly($field->name);

            return ['name' => $name, 'code' => <<<PHP
            /**
             * The {$field->name} as short plain text, for compact listings.
             */
            public function $name(int \$limit = 200): string
            {
                return PlainText::excerpt(\$this->get($property) ?? '', \$limit);
            }
            PHP];
        }

        if ($field->type === FieldType::Date) {
            $imports[] = 'Illuminate\Support\Carbon';
            $name = Str::camel($field->name);

            return ['name' => $name, 'code' => <<<PHP
            public function $name(): ?string
            {
                \$value = \$this->get($property);

                return \$value === null || \$value === '' ? null : Carbon::parse(\$value)->format('F j, Y');
            }
            PHP];
        }

        return null;
    }

    /**
     * @return ?array{name: string, code: string}
     */
    private function commentedFieldMethod(Field $field): ?array
    {
        if ($field->type !== FieldType::Boolean) {
            return null;
        }

        $property = var_export($field->name, true);
        // `is_featured` and `isFeatured` both read as `isFeatured()`, not `isIsFeatured()`.
        $stripped = preg_replace('/^is(_|(?=[A-Z]))/', '', $field->name);
        $name = 'is'.Str::studly($stripped === '' ? $field->name : $stripped);

        return ['name' => $name, 'code' => <<<PHP
        public function $name(): bool
        {
            return (bool) \$this->get($property);
        }
        PHP];
    }

    /**
     * @return array{name: string, code: string}
     */
    private function relationMethod(Relation $relation): array
    {
        $name = Str::camel($relation->name);
        $property = var_export($relation->name, true);
        $nullable = $relation->optional || ! $relation->many;

        $type = match ($relation->kind) {
            RelationKind::Content => $this->contentClass($relation),
            RelationKind::Image => '\\'.Image::class,
            RelationKind::File => '\\'.File::class,
        };

        if ($relation->many) {
            return ['name' => $name, 'code' => <<<PHP
            /**
             * @return list<$type>
             */
            public function $name(): array
            {
                return \$this->get($property) ?? [];
            }
            PHP];
        }

        return ['name' => $name, 'code' => <<<PHP
        public function $name(): ?$type
        {
            return \$this->get($property);
        }
        PHP];
    }

    /**
     * The target type's Entity class name; the base Entity when the target is not in the descriptor.
     */
    private function contentClass(Relation $relation): string
    {
        $target = $relation->to === null ? null : ($this->descriptor->contentTypes[$relation->to] ?? null);

        return $target === null ? 'Entity' : Str::studly($target->bundle);
    }

    private function comment(string $code): string
    {
        return implode("\n", array_map(
            fn (string $line): string => $line === '' ? '//' : '// '.$line,
            explode("\n", $code),
        ));
    }

    private function indent(string $code): string
    {
        return implode("\n", array_map(
            fn (string $line): string => $line === '' ? '' : '    '.$line,
            explode("\n", $code),
        ));
    }
}
