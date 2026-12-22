<?php

declare(strict_types=1);

/**
 * A door that lets every socket through and keeps the parameters it was given.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;

final class RecordingDoor implements DoorInterface
{
    /**
     * @var list<array<string, int|string>>
     */
    public array $seen = [];

    public function refusal(Socket $socket, array $params): string|null
    {
        $this->seen[] = $params;

        return null;
    }
}
