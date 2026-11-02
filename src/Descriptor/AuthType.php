<?php

namespace Proteo\DrupalBackend\Descriptor;

/**
 * How a Destination proves who it is. Each type owns the keys its `auth` entry may carry.
 */
enum AuthType: string
{
    case Basic = 'basic';

    /**
     * The `auth` keys, besides `type`, this type accepts.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return match ($this) {
            self::Basic => ['username', 'password'],
        };
    }
}
