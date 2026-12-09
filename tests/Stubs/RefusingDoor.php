<?php

declare(strict_types=1);

/**
 * A door that lets nobody through.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;

final class RefusingDoor implements DoorInterface
{
    public function refusal(Socket $socket, array $params): string|null
    {
        return 'nobody_gets_in';
    }
}
