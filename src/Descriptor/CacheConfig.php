<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * The content cache windows, in seconds.
 */
final readonly class CacheConfig
{
    /**
     * @param  int  $fresh  Seconds an entry is served without revalidation.
     * @param  int  $stale  Seconds past the fresh window that a stale copy is still served.
     * @param  int  $negative  Seconds an unknown alias is remembered as not found.
     * @param  ?string  $store  A dedicated cache store; null uses the default one.
     */
    public function __construct(
        public bool $enabled = true,
        public int $fresh = 300,
        public int $stale = 86400,
        public int $negative = 60,
        public ?string $store = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data  The `drupal.cache` config.
     */
    public static function from(array $data, string $at = 'drupal.cache'): self
    {
        $defaults = new self;

        return new self(
            enabled: RawValue::bool($data, 'enabled', $defaults->enabled, $at),
            fresh: RawValue::int($data, 'fresh', $defaults->fresh, $at),
            stale: RawValue::int($data, 'stale', $defaults->stale, $at),
            negative: RawValue::int($data, 'negative', $defaults->negative, $at),
            store: RawValue::nullableString($data, 'store', $at),
        );
    }

    /**
     * @return list<string>
     */
    public function problems(string $at = 'drupal.cache'): array
    {
        $stores = (array) config('cache.stores', []);

        return array_values(array_filter([
            $this->fresh < 0 ? "$at.fresh: [$this->fresh] cannot be negative." : null,
            $this->stale < 0 ? "$at.stale: [$this->stale] cannot be negative." : null,
            $this->negative < 0 ? "$at.negative: [$this->negative] cannot be negative." : null,
            $this->store !== null && ! array_key_exists($this->store, $stores) ? "$at.store: [$this->store] is not a store in config/cache.php." : null,
        ]));
    }
}
