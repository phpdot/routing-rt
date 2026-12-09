<?php

declare(strict_types=1);

/**
 * One message a page sent over its socket, as its handler receives it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Channel;

use PHPdot\Contracts\Realtime\SocketIdentity;
use PHPdot\Realtime\Socket;

final readonly class SocketMessage
{
    /**
     * @param string $event The event's name, such as posts.read
     * @param mixed $data What the page sent with it: any JSON value
     * @param Socket $socket The socket it came over
     * @param array<string, int|string> $params The socket route's parameters
     * @param SocketIdentity $identity Who the socket belongs to and the message runs as; its id is `guest` when no door identified it
     * @param bool $answers Whether the event is answered; false for a fire-and-forget one
     */
    public function __construct(
        public string $event,
        public mixed $data,
        public Socket $socket,
        public array $params,
        public SocketIdentity $identity,
        public bool $answers = true,
    ) {}
}
