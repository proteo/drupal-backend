<?php

namespace Proteo\DrupalBackend\Upload\Attributes;

use Attribute;
use LogicException;

/**
 * The JSON:API resource an Upload class creates.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Resource
{
    /**
     * @param  string  $type  The JSON:API resource type, e.g. `node--submission`.
     * @param  ?string  $path  Where it is POSTed under the JSON:API root. Null derives `entity-type/bundle` from a
     *                         `node--submission` style type; set it when JSON:API Extras renamed the resource.
     */
    public function __construct(public string $type, public ?string $path = null) {}

    /**
     * The resource path under the JSON:API root, e.g. `node/submission`.
     *
     * @throws LogicException When the attribute is still the scaffolded placeholder or no path can be derived.
     */
    public function resolvedPath(string $class): string
    {
        if ($this->type === '' || strtoupper($this->type) === 'TODO') {
            throw new LogicException("[$class] declares #[Resource] without a resource type; set the JSON:API type it creates.");
        }

        if ($this->path !== null && trim($this->path, '/') !== '') {
            return trim($this->path, '/');
        }

        if (preg_match('/^([a-z0-9_]+)--([a-z0-9_]+)$/i', $this->type, $match) !== 1) {
            throw new LogicException("[$class] declares #[Resource] type [$this->type] without a path; use an [entity-type--bundle] type or set path:.");
        }

        return "$match[1]/$match[2]";
    }
}
