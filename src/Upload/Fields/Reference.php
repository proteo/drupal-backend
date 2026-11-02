<?php

namespace Proteo\DrupalBackend\Upload\Fields;

/**
 * A reference to existing Drupal content by UUID.
 */
final readonly class Reference extends Field
{
    /**
     * @param  string  $targetType  The JSON:API type of the target, e.g. `node--book`.
     * @param  bool  $many  Whether the input is a list of UUIDs.
     */
    public function __construct(public string $targetType, ?string $field = null, public bool $many = false)
    {
        parent::__construct($field);
    }
}
