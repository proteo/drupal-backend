<?php

namespace Proteo\DrupalBackend\Content;

use LogicException;

/**
 * A view read a wildcard name on an entity that was not loaded through its item page, so nothing is bound to it.
 */
class UnboundWildcard extends LogicException
{
    public static function named(string $name, string $contentType): self
    {
        return new self("[$name] is a wildcard segment of content type [$contentType], bound only on the item page; this entity was not loaded there. Check with has() or isset() first.");
    }
}
