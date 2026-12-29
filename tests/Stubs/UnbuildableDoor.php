<?php

declare(strict_types=1);

/**
 * A door that cannot be built, as one whose connection was waited for in vain.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;
use RuntimeException;

final class UnbuildableDoor implements DoorInterface
{
    public function __construct()
    {
        throw new RuntimeException('No connection was free.');
    }

    public function refusal(Socket $socket, array $params): string|null
    {
        return null;
    }
}
