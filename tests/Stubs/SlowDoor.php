<?php

declare(strict_types=1);

/**
 * An open-time middleware that yields before deciding, as one that reads a database does.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use Closure;
use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Channel\Ack;
use PHPdot\Routing\RouterRT\Contract\WebSocketMiddleware;
use Swoole\Coroutine;

final class SlowDoor implements WebSocketMiddleware
{
    public function __construct(
        private readonly bool $admits,
        private readonly float $seconds = 0.05,
    ) {}

    public function process(Socket $socket, string $event, array $params, array $data, Ack|null $ack, Closure $next): void
    {
        Coroutine::sleep($this->seconds);

        if ($this->admits) {
            $next();
        }
    }
}
