<?php

declare(strict_types=1);

/**
 * Runs around every message of a socket route, before its handler.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Contract;

use Closure;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;

interface MessageMiddlewareInterface
{
    /**
     * @param SocketMessage $message
     * @param Closure(SocketMessage): mixed $next The rest of the chain, ending in the handler
     *
     * @return mixed What the client is answered with: the handler's result, or this middleware's own
     */
    public function process(SocketMessage $message, Closure $next): mixed;
}
