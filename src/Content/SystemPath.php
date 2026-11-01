<?php

namespace Proteo\DrupalBackend\Content;

use Proteo\DrupalBackend\Descriptor\ContentType;

/**
 * Drupal's own path for an entity, `/node/{nid}` or `/taxonomy/term/{tid}`: what an item without an alias is served at.
 */
final class SystemPath
{
    private const string PATTERN = '#^/?(?:node|taxonomy/term)/[1-9][0-9]*$#';

    /**
     * Whether a path or URL segment is a system path; the leading slash is optional.
     */
    public static function matches(string $path): bool
    {
        return preg_match(self::PATTERN, $path) === 1;
    }

    /**
     * The `{alias}` route constraint: the configured alias pattern, plus the type's system path, which it
     * never has to admit itself since the package links to system paths on its own.
     */
    public static function routePattern(ContentType $type, string $aliasPattern): string
    {
        return match ($type->internalIdKey()) {
            'nid' => "(?:$aliasPattern)|node/[1-9][0-9]*",
            'tid' => "(?:$aliasPattern)|taxonomy/term/[1-9][0-9]*",
            default => $aliasPattern,
        };
    }

    /**
     * The system path of an entity of the type, by its internal id.
     */
    public static function of(ContentType $type, int $id): string
    {
        return ($type->entityType === 'taxonomy_term' ? '/taxonomy/term/' : '/node/').$id;
    }
}
