<?php

namespace Proteo\DrupalBackend\Upload\Fields;

/**
 * Maps one input key to a Drupal field. Declared in code by Upload::fields(), never in the descriptor.
 */
abstract readonly class Field
{
    /**
     * @param  ?string  $field  The Drupal field machine name; the input key when null.
     */
    public function __construct(public ?string $field = null) {}

    public function drupalField(string $inputKey): string
    {
        return $this->field ?? $inputKey;
    }
}
