<?php

declare(strict_types=1);

/**
 * A door that finds nobody signed in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;

final class SignedOutDoor implements DoorInterface
{
    public function refusal(Socket $socket, array $params): string|null
    {
        throw new NobodySignedIn('Sign in first.');
    }
}
