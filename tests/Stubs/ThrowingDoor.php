<?php

declare(strict_types=1);

/**
 * A door whose check breaks, as one whose database is unreachable does.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;
use RuntimeException;

final class ThrowingDoor implements DoorInterface
{
    public function refusal(Socket $socket, array $params): string|null
    {
        throw new RuntimeException('the session store is unreachable');
    }
}
