<?php

declare(strict_types=1);

/**
 * A door that yields before deciding, as one that reads a database does.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;
use Swoole\Coroutine;

final class SlowDoor implements DoorInterface
{
    public function __construct(
        private readonly bool $admits,
        private readonly float $seconds = 0.05,
    ) {}

    public function refusal(Socket $socket, array $params): string|null
    {
        Coroutine::sleep($this->seconds);

        return $this->admits ? null : 'decided_slowly';
    }
}
