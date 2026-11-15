<?php

namespace Proteo\DrupalBackend\Upload;

use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\Destination;
use Proteo\DrupalBackend\Descriptor\InvalidDescriptor;

/**
 * Hands out the client of each Destination the descriptor declares.
 *
 * Writes never touch the content cache, so this has no part in DrupalManager or flushing.
 *
 * @internal
 */
class DestinationManager
{
    /** @var array<string, DestinationClient> */
    private array $resolved = [];

    public function __construct(private readonly Descriptor $descriptor) {}

    /**
     * @param  string  $upload  The Upload class asking, which a test recorder uses to scope its failures; unused here.
     *
     * @throws InvalidDescriptor When a value the destination needs is blank.
     */
    public function client(string $name, string $upload = ''): DestinationWriter
    {
        return $this->resolved[$name] ??= $this->make($this->descriptor->destination($name));
    }

    /**
     * The languages the Destination's Drupal accepts for writes; empty when it is not localized.
     *
     * @return list<string>
     */
    public function languages(string $name): array
    {
        return $this->descriptor->destination($name)->languages;
    }

    private function make(Destination $destination): DestinationClient
    {
        // Blank values depend on the environment, so they surface on first use rather than at boot.
        if (($blank = $destination->blankKeys()) !== []) {
            throw InvalidDescriptor::because("destinations.$destination->name.{$blank[0]}", 'is blank; set it (check the environment variables it reads)'.(count($blank) > 1 ? '; also blank: '.implode(', ', array_slice($blank, 1)) : ''));
        }

        $at = "destinations.$destination->name";
        $source = $destination->source !== null ? $this->descriptor->source($destination->source) : null;

        $http = $this->descriptor->http
            ->with($source->overrides ?? [], "sources.$source?->name")
            ->with($destination->overrides, $at);

        return new DestinationClient(
            name: $destination->name,
            baseUrl: (string) $destination->baseUrl,
            jsonapiPath: $destination->jsonapiPath,
            auth: $destination->auth,
            // Reads for reconciling: authenticated, one attempt, like the writes.
            reader: new DrupalClient(
                baseUrl: (string) $destination->baseUrl,
                jsonapiPath: $destination->jsonapiPath,
                timeout: $http->timeout,
                connectTimeout: $http->connectTimeout,
                retries: 0,
                auth: $destination->auth,
            ),
            timeout: $http->timeout,
            connectTimeout: $http->connectTimeout,
        );
    }
}
