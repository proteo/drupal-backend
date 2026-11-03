<?php

namespace Proteo\DrupalBackend\Content;

use LogicException;

/**
 * bound() was called with a name that is not a wildcard segment of the type, or on an entity not loaded through its item page.
 */
class UnboundWildcard extends LogicException
{
    public static function named(string $name, string $contentType): self
    {
        return new self("[$name] is not bound on this [$contentType] entity: it must be a wildcard segment of the type's path structure, and bound() works only on an entity loaded through its item page.");
    }
}
