<?php

namespace Proteo\DrupalBackend\Descriptor;

final readonly class RelatedConfig
{
    /**
     * @param  int  $maxRequests  Related content sends one request per target type and criterion; a request over this many is a configuration error.
     */
    public function __construct(public int $maxRequests = 12) {}

    /**
     * @param  array<string, mixed>  $data  The `drupal.related` config.
     */
    public static function from(array $data, string $at = 'drupal.related'): self
    {
        return new self(RawValue::int($data, 'max_requests', (new self)->maxRequests, $at));
    }

    /**
     * @return list<string>
     */
    public function problems(string $at = 'drupal.related'): array
    {
        return $this->maxRequests < 1 ? ["$at.max_requests: [$this->maxRequests] must be at least 1."] : [];
    }
}
