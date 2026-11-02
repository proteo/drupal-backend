<?php

namespace Proteo\DrupalBackend\Upload\Attributes;

use Attribute;

/**
 * Names the descriptor `destinations` entry an Upload class sends to.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Destination
{
    public function __construct(public string $name) {}
}
