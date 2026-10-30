<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * How requests to Drupal are made: the shared settings, which a Source may override.
 */
final readonly class HttpConfig
{
    /** The keys a Source may set to differ from the shared settings. */
    public const array KEYS = ['timeout', 'connect_timeout', 'retries', 'retry_delay_ms'];

    /**
     * @param  int  $timeout  Seconds for the whole request.
     * @param  int  $connectTimeout  Seconds to wait for a connection.
     * @param  int  $retries  Extra attempts for GET requests after a connection error or 5xx.
     * @param  int  $retryDelayMs  Pause between attempts.
     */
    public function __construct(
        public int $timeout = 10,
        public int $connectTimeout = 3,
        public int $retries = 2,
        public int $retryDelayMs = 200,
    ) {}

    /**
     * @param  array<string, mixed>  $data  The `drupal` config.
     */
    public static function from(array $data, string $at = 'drupal'): self
    {
        return (new self)->with($data, $at);
    }

    /**
     * These settings with the values `$overrides` declares replaced.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function with(array $overrides, string $at): self
    {
        return new self(
            timeout: RawValue::int($overrides, 'timeout', $this->timeout, $at),
            connectTimeout: RawValue::int($overrides, 'connect_timeout', $this->connectTimeout, $at),
            retries: RawValue::int($overrides, 'retries', $this->retries, $at),
            retryDelayMs: RawValue::int($overrides, 'retry_delay_ms', $this->retryDelayMs, $at),
        );
    }

    /**
     * @return list<string>
     */
    public function problems(string $at): array
    {
        return array_values(array_filter([
            $this->timeout < 1 ? "$at.timeout: [$this->timeout] must be at least 1 second." : null,
            $this->connectTimeout < 1 ? "$at.connect_timeout: [$this->connectTimeout] must be at least 1 second." : null,
            $this->retries < 0 ? "$at.retries: [$this->retries] cannot be negative." : null,
            $this->retryDelayMs < 0 ? "$at.retry_delay_ms: [$this->retryDelayMs] cannot be negative." : null,
        ]));
    }
}
