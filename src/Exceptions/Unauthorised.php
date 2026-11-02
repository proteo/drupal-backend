<?php

namespace Proteo\DrupalBackend\Exceptions;

/**
 * The upload user was refused (401, or 403 on a write). A configuration problem, never the visitor's.
 */
final class Unauthorised extends DrupalException
{
    public function status(): int
    {
        return 500;
    }

    protected function publicMessage(): string
    {
        return 'The submission could not be sent.';
    }
}
