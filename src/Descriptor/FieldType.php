<?php

namespace Proteo\DrupalBackend\Descriptor;

use Closure;
use Proteo\DrupalBackend\Search\PlainText;

/**
 * What a Field holds, and everything that differs by it: how the mapper reads the value, how the contract
 * describes it, what the fake samples, and whether it can fill an SEO slot. A new type is added here only.
 */
enum FieldType: string
{
    case String = 'string';
    case Html = 'html';
    case Date = 'date';
    case Excerpt = 'excerpt';
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Object = 'object';

    /**
     * The value an optional field of this type takes from what Drupal sent; null (or '' for html) when unusable.
     *
     * @param  ?int  $length  An excerpt's length; 200 when the field declares none.
     * @param  Closure(string): string  $html  Rewrites a formatted text's links for its Source.
     */
    public function read(mixed $value, ?int $length, Closure $html): mixed
    {
        return match ($this) {
            self::Html => is_string($value) && $value !== '' ? $html($value) : '',
            self::Excerpt => is_string($value) && $value !== '' ? PlainText::excerpt($value, $length ?? 200) : null,
            self::Integer => is_numeric($value) ? (int) $value : null,
            self::Boolean => is_bool($value) ? $value : null,
            // Opaque: passed through as Drupal sent it (ADR 0006).
            self::Object => is_array($value) && $value !== [] ? $value : null,
            self::String, self::Date => is_string($value) && $value !== '' ? $value : null,
        };
    }

    /**
     * How `drupal:contract` names the attribute Drupal must expose.
     */
    public function describe(): string
    {
        return match ($this) {
            self::Html => 'text (formatted, with `value`)',
            self::Date => 'date (ISO 8601)',
            self::Excerpt => 'text (plain, shortened here)',
            self::Integer => 'integer',
            self::Boolean => 'boolean',
            self::Object => 'object (associative array)',
            self::String => 'string',
        };
    }

    /**
     * A value FakesDrupal writes for the field, which read() maps back.
     *
     * @param  string  $text  A readable sample built from the field's name.
     */
    public function sample(string $text, int $n): mixed
    {
        return match ($this) {
            self::Html, self::Excerpt => "<p>$text</p>",
            self::Date => '2024-01-01T00:00:00+00:00',
            self::Integer => $n,
            self::Boolean => true,
            self::Object => ['key' => 'value'],
            self::String => $text,
        };
    }

    /**
     * Whether the field has text to show in an SEO slot; an object field has none.
     */
    public function hasText(): bool
    {
        return $this !== self::Object;
    }
}
