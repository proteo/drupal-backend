<?php

namespace Proteo\DrupalBackend\Exceptions;

use Throwable;

/**
 * Drupal refused the submitted data (422). Its field messages are meant for the form.
 */
final class Rejected extends DrupalException
{
    /**
     * @param  array<string, list<string>>  $messages  Drupal's messages keyed by the Drupal field they are about; `''` holds those about none.
     * @param  array<string, mixed>  $upstream
     */
    public function __construct(
        public readonly array $messages,
        array $upstream = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($upstream, $previous);
    }

    public function status(): int
    {
        return 422;
    }

    protected function publicMessage(): string
    {
        return 'The submission could not be accepted.';
    }
}
