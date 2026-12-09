<?php

declare(strict_types=1);

/**
 * Message middleware that records the order it ran in and can answer in the handler's place.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use Closure;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;
use PHPdot\Routing\RouterRT\Contract\MessageMiddlewareInterface;

final class RecordingMessageMiddleware implements MessageMiddlewareInterface
{
    /**
     * @var list<string>
     */
    public array $order = [];

    public mixed $answerInstead = null;

    public function process(SocketMessage $message, Closure $next): mixed
    {
        $this->order[] = 'before:' . $message->event;

        if ($this->answerInstead !== null) {
            return $this->answerInstead;
        }

        $result = $next($message);
        $this->order[] = 'after:' . $message->event;

        return $result;
    }
}
