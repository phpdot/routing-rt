<?php

declare(strict_types=1);

/**
 * Keeps one socket from costing its worker more than a page ever would: it closes a socket with
 * too many frames unanswered at once, and drops a fire-and-forget frame repeated faster than
 * its floor. Everything is kept in the worker's memory, where the socket lives.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Message;

use Closure;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;
use PHPdot\Routing\RouterRT\Contract\MessageMiddlewareInterface;
use WeakMap;

#[Singleton]
final class Throttle implements MessageMiddlewareInterface
{
    public const int TOO_MANY = 4429;

    /**
     * @var WeakMap<Socket, int>
     */
    private WeakMap $flying;

    /**
     * @var WeakMap<Socket, array<string, float>>
     */
    private WeakMap $sent;

    /**
     * @param int $most The most frames one socket may have unanswered at once; the next closes it
     * @param float $floor The fastest one socket may repeat one fire-and-forget frame, in seconds
     * @param array<string, float> $floors A floor of its own for an event, by name, answered or not
     * @param int $remembered How many frames are remembered for one socket before starting over
     */
    public function __construct(
        private readonly int $most = 10,
        private readonly float $floor = 0.04,
        private readonly array $floors = [],
        private readonly int $remembered = 64,
    ) {
        $this->flying = new WeakMap();
        $this->sent = new WeakMap();
    }

    /**
     * A frame with the same event and the same data is the same frame: an activity's stop is
     * apart from its start, so a quick stop is never lost to the start before it.
     *
     * @param SocketMessage $message
     * @param Closure(SocketMessage): mixed $next
     *
     * @return mixed
     */
    public function process(SocketMessage $message, Closure $next): mixed
    {
        $socket = $message->socket;
        $flying = $this->flying[$socket] ?? 0;

        if ($flying >= $this->most) {
            $socket->disconnect(self::TOO_MANY, 'too many frames in flight');

            return null;
        }

        $floor = $this->floors[$message->event] ?? ($message->answers ? 0.0 : $this->floor);

        if ($floor > 0.0 && $this->tooSoon($socket, $message->event . '|' . json_encode($message->data), $floor)) {
            return null;
        }

        $this->flying[$socket] = $flying + 1;

        try {
            return $next($message);
        } finally {
            $left = ($this->flying[$socket] ?? 1) - 1;

            if ($left <= 0) {
                unset($this->flying[$socket]);
            } else {
                $this->flying[$socket] = $left;
            }
        }
    }

    private function tooSoon(Socket $socket, string $key, float $floor): bool
    {
        $now = microtime(true);
        $sent = $this->sent[$socket] ?? [];

        if ($now - ($sent[$key] ?? 0.0) < $floor) {
            return true;
        }

        if (count($sent) >= $this->remembered) {
            $sent = [];
        }

        $sent[$key] = $now;
        $this->sent[$socket] = $sent;

        return false;
    }
}
