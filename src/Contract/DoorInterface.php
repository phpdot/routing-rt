<?php

declare(strict_types=1);

/**
 * Decides, once, whether a socket may open. A door is also where the application says who the
 * socket belongs to and which rooms it starts in, because nothing else runs at open.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Contract;

use PHPdot\Realtime\Socket;

interface DoorInterface
{
    /**
     * Why this socket may not open, or null to let it through.
     *
     * @param Socket $socket The socket being opened; its request is the upgrade request
     * @param array<string, int|string> $params The route's parameters
     *
     * @return string|null A short reason for the security log, never shown to the client
     */
    public function refusal(Socket $socket, array $params): string|null;
}
