<?php

namespace Proteo\DrupalBackend\Testing\Uploads;

use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Upload\DestinationClient;
use Proteo\DrupalBackend\Upload\DestinationManager;
use Proteo\DrupalBackend\Upload\Upload;

/**
 * Stands in for the DestinationManager: every destination is the one recording client.
 *
 * @internal
 */
final class FakeDestinationManager extends DestinationManager
{
    public function __construct(private readonly Descriptor $descriptor, public readonly FakeDestinationClient $fake = new FakeDestinationClient) {}

    public function client(string $name): DestinationClient
    {
        $destination = $this->descriptor->destination($name);
        $base = $destination->baseUrl ?? ($destination->source !== null ? $this->descriptor->source($destination->source)->baseUrl : 'https://drupal.test');

        $this->fake->using($name, $this->calling(), rtrim($base, '/').$destination->jsonapiPath);

        return $this->fake;
    }

    /**
     * The Upload class asking, so a failure can be scoped to one.
     */
    private function calling(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 6) as $frame) {
            if (($frame['object'] ?? null) instanceof Upload) {
                return $frame['object']::class;
            }
        }

        return '';
    }
}
