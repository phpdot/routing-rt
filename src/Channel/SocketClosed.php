<?php

declare(strict_types=1);

/**
 * A socket closed. Its close handlers hear this while the socket is still in its rooms.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Channel;

use PHPdot\Contracts\Realtime\SocketIdentity;
use PHPdot\Realtime\Socket;

final readonly class SocketClosed
{
    /**
     * @param Socket $socket
     * @param array<string, int|string> $params The socket route's parameters
     * @param SocketIdentity $identity Who the socket belonged to and the handler runs as; its id is `guest` when no door identified it
     * @param list<string> $rooms The rooms it was in when it closed
     */
    public function __construct(
        public Socket $socket,
        public array $params,
        public SocketIdentity $identity,
        public array $rooms,
    ) {}
}
