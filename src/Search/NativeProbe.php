<?php

namespace Proteo\DrupalBackend\Search;

/**
 * One query the native collection of a content type must accept for searching to work, and how to fix a rejection.
 */
final readonly class NativeProbe
{
    /**
     * @param  string  $check  What is probed, e.g. "Native sort `title`".
     * @param  array<string, mixed>  $query
     * @param  string  $hint  What to change in Drupal when the collection rejects the query.
     */
    public function __construct(public string $check, public array $query, public string $hint) {}
}
