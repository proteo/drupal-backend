<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * Reads settings declared raw in the config, e.g. straight from `env()`: a missing,
 * null or blank value means "use the default", anything else must have the right shape.
 */
final class RawValue
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidDescriptor
     */
    public static function int(array $data, string $key, int $default, string $at): int
    {
        $value = $data[$key] ?? null;
        $value = is_string($value) ? trim($value) : $value;

        return match (true) {
            $value === null || $value === '' => $default,
            is_int($value) => $value,
            is_numeric($value) => (int) $value,
            default => throw InvalidDescriptor::because("$at.$key", 'an integer is required'),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidDescriptor
     */
    public static function bool(array $data, string $key, bool $default, string $at): bool
    {
        $value = $data[$key] ?? null;
        $value = is_string($value) ? trim($value) : $value;

        if ($value === null || $value === '') {
            return $default;
        }

        return is_bool($value) || is_int($value) || is_string($value)
            ? (filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? throw InvalidDescriptor::because("$at.$key", 'a boolean is required'))
            : throw InvalidDescriptor::because("$at.$key", 'a boolean is required');
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidDescriptor
     */
    public static function nullableString(array $data, string $key, string $at): ?string
    {
        $value = $data[$key] ?? null;

        if ($value !== null && ! is_scalar($value)) {
            throw InvalidDescriptor::because("$at.$key", 'a string is required');
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
