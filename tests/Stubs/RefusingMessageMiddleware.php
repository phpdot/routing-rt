<?php

declare(strict_types=1);

/**
 * A message middleware that refuses every message.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use Closure;
use PHPdot\Error\ErrorBag;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;
use PHPdot\Routing\RouterRT\Contract\MessageMiddlewareInterface;

final class RefusingMessageMiddleware implements MessageMiddlewareInterface
{
    public function process(SocketMessage $message, Closure $next): mixed
    {
        return new ErrorBag()->add(AppErrors::EVENT_UNKNOWN);
    }
}
