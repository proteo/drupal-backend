<?php

namespace Proteo\DrupalBackend\Upload;

use InvalidArgumentException;
use Proteo\DrupalBackend\Upload\Attributes\Resource;
use Proteo\DrupalBackend\Upload\Fields\Field;
use Proteo\DrupalBackend\Upload\Fields\File;
use Proteo\DrupalBackend\Upload\Fields\Files;
use Proteo\DrupalBackend\Upload\Fields\Formatted;
use Proteo\DrupalBackend\Upload\Fields\Reference;
use Proteo\DrupalBackend\Upload\Fields\Text;

/**
 * Turns input and declared fields into the JSON:API document to POST. Undeclared input keys are ignored;
 * a missing or null value leaves the Drupal field to its default.
 *
 * @internal
 */
final class PayloadBuilder
{
    public const string FILE_TYPE = 'file--file';

    /**
     * @param  array<string, Field>  $fields  Input key => field.
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> Drupal field => value.
     */
    public function attributes(array $fields, array $input): array
    {
        $attributes = [];

        foreach ($fields as $key => $field) {
            $value = $input[$key] ?? null;

            if ($value === null || ! ($field instanceof Text || $field instanceof Formatted)) {
                continue;
            }

            $attributes[$field->drupalField($key)] = $field instanceof Formatted ? ['value' => $value, 'format' => $field->format] : $value;
        }

        return $attributes;
    }

    /**
     * The references to existing content. Files are added by fileRelationships() once they are stored.
     *
     * @param  array<string, Field>  $fields
     * @param  array<string, mixed>  $input
     * @return array<string, array{data: mixed}>
     */
    public function relationships(array $fields, array $input): array
    {
        $relationships = [];

        foreach ($fields as $key => $field) {
            $value = $input[$key] ?? null;

            if (! $field instanceof Reference || $value === null) {
                continue;
            }

            $identifiers = array_map(fn (mixed $uuid): array => $this->identifier($field->targetType, $uuid, $key), $field->many ? array_values((array) $value) : [$value]);

            $relationships[$field->drupalField($key)] = ['data' => $field->many ? $identifiers : $identifiers[0]];
        }

        return $relationships;
    }

    /**
     * @param  array<string, Field>  $fields
     * @param  array<string, list<string>>  $uuids  Input key => the UUIDs of its stored files.
     * @return array<string, array{data: mixed}>
     */
    public function fileRelationships(array $fields, array $uuids): array
    {
        $relationships = [];

        foreach ($uuids as $key => $list) {
            $field = $fields[$key] ?? null;

            if (! ($field instanceof File || $field instanceof Files) || $list === []) {
                continue;
            }

            $identifiers = array_map(fn (string $uuid): array => $this->identifier(self::FILE_TYPE, $uuid, $key), $list);

            $relationships[$field->drupalField($key)] = ['data' => $field instanceof Files ? $identifiers : $identifiers[0]];
        }

        return $relationships;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $relationships
     * @return array{data: array<string, mixed>}
     */
    public function document(Resource $resource, string $uuid, array $attributes, array $relationships): array
    {
        return ['data' => array_filter([
            'type' => $resource->type,
            'id' => $uuid,
            'attributes' => $attributes,
            'relationships' => $relationships,
        ], fn (mixed $value): bool => $value !== [])];
    }

    /**
     * @return array{type: string, id: string}
     */
    private function identifier(string $type, mixed $uuid, string $key): array
    {
        if (! is_string($uuid) || $uuid === '') {
            throw new InvalidArgumentException("Input [$key] must be a UUID string.");
        }

        return ['type' => $type, 'id' => $uuid];
    }
}
