<?php

declare(strict_types=1);

/**
 * A message middleware that hands on another question than it was given.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use Closure;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;
use PHPdot\Routing\RouterRT\Contract\MessageMiddlewareInterface;

final class NarrowingMessageMiddleware implements MessageMiddlewareInterface
{
    public mixed $instead = null;

    public function process(SocketMessage $message, Closure $next): mixed
    {
        return $next(new SocketMessage(event: $message->event, data: $this->instead, socket: $message->socket, params: $message->params, identity: $message->identity, answers: $message->answers));
    }
}
