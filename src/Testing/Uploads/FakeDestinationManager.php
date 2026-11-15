<?php

namespace Proteo\DrupalBackend\Testing\Uploads;

use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Upload\DestinationManager;
use Proteo\DrupalBackend\Upload\DestinationWriter;

/**
 * Stands in for the DestinationManager: every destination is the one recording client.
 *
 * @internal
 */
final class FakeDestinationManager extends DestinationManager
{
    public function __construct(private readonly Descriptor $descriptor, public readonly FakeDestinationClient $fake = new FakeDestinationClient) {}

    public function languages(string $name): array
    {
        return $this->descriptor->destination($name)->languages;
    }

    public function client(string $name, string $upload = ''): DestinationWriter
    {
        $destination = $this->descriptor->destination($name);
        $base = $destination->baseUrl ?? ($destination->source !== null ? $this->descriptor->source($destination->source)->baseUrl : 'https://drupal.test');

        $this->fake->using($name, $upload, rtrim($base, '/').$destination->jsonapiPath);

        return $this->fake;
    }
}
