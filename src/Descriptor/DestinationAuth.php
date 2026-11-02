<?php

namespace Proteo\DrupalBackend\Descriptor;

use Illuminate\Http\Client\PendingRequest;

/**
 * The credentials a Destination sends with every request.
 */
final readonly class DestinationAuth
{
    /**
     * @param  ?string  $username  Null when blank, e.g. an unset environment variable.
     * @param  ?string  $password  Null when blank.
     */
    public function __construct(
        public AuthType $type = AuthType::Basic,
        public ?string $username = null,
        public ?string $password = null,
    ) {}

    /**
     * The request with this authorization added; the one place a type becomes a header.
     */
    public function applyTo(PendingRequest $request): PendingRequest
    {
        return match ($this->type) {
            AuthType::Basic => $request->withBasicAuth((string) $this->username, (string) $this->password),
        };
    }

    /**
     * The `auth` keys that are blank, as descriptor paths relative to the Destination.
     *
     * @return list<string>
     */
    public function blankKeys(): array
    {
        return match ($this->type) {
            AuthType::Basic => array_keys(array_filter([
                'auth.username' => $this->username === null,
                'auth.password' => $this->password === null,
            ])),
        };
    }
}
