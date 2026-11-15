<?php

namespace Proteo\DrupalBackend\Cache;

use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\Source;

/**
 * Hands out the cached client of each Source the descriptor declares, and
 * owns flushing, so a Source's dependents are never forgotten.
 */
class DrupalManager
{
    /** @var array<string, CachedDrupal> */
    private array $resolved = [];

    public function __construct(private readonly Descriptor $descriptor) {}

    /**
     * @param  ?string  $name  The default Source when omitted.
     * @param  string  $prefix  The fetch prefix (see `LocalizationConfig::prefixFor()`); empty for the Source's default language.
     */
    public function source(?string $name = null, string $prefix = ''): CachedDrupal
    {
        $name ??= $this->descriptor->defaultSource;

        return $this->resolved[$name."\0".$prefix] ??= new CachedDrupal($this->client($this->descriptor->source($name), $prefix), $name, $this->descriptor->search->cacheSeconds, $this->descriptor->cache, $prefix);
    }

    public function client(Source $source, string $prefix = ''): DrupalClient
    {
        // A Source's own overrides win over the shared settings.
        $http = $this->descriptor->http->with($source->overrides, "sources.$source->name");

        return new DrupalClient(
            baseUrl: $source->baseUrl,
            jsonapiPath: $source->jsonapiPath,
            timeout: $http->timeout,
            connectTimeout: $http->connectTimeout,
            retries: $http->retries,
            retryDelayMs: $http->retryDelayMs,
            prefix: $prefix,
        );
    }

    /**
     * Flushes a Source and, transitively, the Sources its `flush_cache.also.sources` names.
     *
     * @return list<string> The Sources flushed.
     */
    public function flush(string $name): array
    {
        $pending = [$name];
        $flushed = [];

        while ($pending !== []) {
            $current = array_shift($pending);

            if (in_array($current, $flushed, true)) {
                continue;
            }

            $this->source($current)->flush();
            $flushed[] = $current;
            array_push($pending, ...$this->descriptor->source($current)->flushAlsoSources);
        }

        return $flushed;
    }

    /**
     * @return list<string> The Sources flushed.
     */
    public function flushAll(): array
    {
        foreach (array_keys($this->descriptor->sources) as $name) {
            $this->source($name)->flush();
        }

        return array_keys($this->descriptor->sources);
    }
}
