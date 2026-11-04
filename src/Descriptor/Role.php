<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * How the system treats a content type; the set is closed.
 */
enum Role: string
{
    case Primary = 'primary';
    case Facet = 'facet';
    case Page = 'page';
    case Reference = 'reference';

    /**
     * The role the entity type gives a content type: a node is a Primary, anything else a Facet. `role` may
     * only narrow a node to a Page or Reference.
     */
    public static function defaultFor(string $entityType): self
    {
        return $entityType === 'node' ? self::Primary : self::Facet;
    }
}
