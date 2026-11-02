<?php

namespace Proteo\DrupalBackend\Upload\Fields;

/**
 * A text attribute with a text format, sent as `{value, format}`.
 */
final readonly class Formatted extends Field
{
    /**
     * @param  string  $format  The Drupal text format machine name, e.g. `basic_html`; the Drupal user needs access to it.
     */
    public function __construct(public string $format, ?string $field = null)
    {
        parent::__construct($field);
    }
}
