<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * The entity types that have a path alias, an internal id and a system path; the set is closed.
 * Keyed by the Drupal entity type name, so it answers before a content type exists.
 */
enum PathCapability: string
{
    case Node = 'node';
    case TaxonomyTerm = 'taxonomy_term';

    /**
     * The reserved `fields` entry naming Drupal's internal id for the entity type: `nid` or `tid`.
     */
    public function internalIdKey(): string
    {
        return match ($this) {
            self::Node => 'nid',
            self::TaxonomyTerm => 'tid',
        };
    }

    /**
     * The capability behind a reserved internal id key (`nid` or `tid`).
     */
    public static function forInternalIdKey(string $key): ?self
    {
        return array_find(self::cases(), fn (self $capability): bool => $capability->internalIdKey() === $key);
    }

    /**
     * The system path of an entity by its internal id, with the leading slash.
     */
    public function systemPath(int $id): string
    {
        return '/'.$this->systemPathPrefix().$id;
    }

    /**
     * A regular expression matching the system path without its leading slash, e.g. `node/[1-9][0-9]*`.
     */
    public function systemPathPattern(): string
    {
        return $this->systemPathPrefix().'[1-9][0-9]*';
    }

    /**
     * The entity type names, for messages: `node and taxonomy_term`.
     */
    public static function names(): string
    {
        return implode(' and ', array_column(self::cases(), 'value'));
    }

    private function systemPathPrefix(): string
    {
        return match ($this) {
            self::Node => 'node/',
            self::TaxonomyTerm => 'taxonomy/term/',
        };
    }
}
