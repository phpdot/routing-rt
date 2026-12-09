<?php

declare(strict_types=1);

/**
 * A door that admits a socket carrying the right cookie, says who it belongs to and seats it in a room.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Contracts\Realtime\SocketIdentity;
use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;

final class SignedInDoor implements DoorInterface
{
    public int $asked = 0;

    public function refusal(Socket $socket, array $params): string|null
    {
        $this->asked++;
        $user = $socket->request()->getCookieParams()['user'] ?? null;

        if (!is_string($user) || $user === '') {
            return 'not_signed_in';
        }

        $socket->identify(new SocketIdentity($user, ['workspace_id' => 'w1', 'app' => $params['app'] ?? null]));
        $socket->subscribe('u:' . $user);

        return null;
    }
}
