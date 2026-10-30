<?php

namespace Proteo\DrupalBackend\Tests\Fixtures\Entities;

use Proteo\DrupalBackend\Content\Entity;

final readonly class Talk extends Entity
{
    public function decodedTitle(): string
    {
        return html_entity_decode($this->get('title'));
    }
}
