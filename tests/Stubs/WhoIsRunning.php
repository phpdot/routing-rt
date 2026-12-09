<?php

declare(strict_types=1);

/**
 * A socket handler that records who the application says is running, before and after it waits.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Iam\Identities\Actor;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Routing\RouterRT\Channel\SocketClosed;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;
use Swoole\Coroutine;

final class WhoIsRunning
{
    /** @var array<string, list<string>> What each socket's handler saw, by the socket's own actor */
    public array $seen = [];

    /** @var list<string> */
    public array $closed = [];

    public function __construct(
        private readonly IdentityContext $context,
    ) {}

    public function ask(SocketMessage $message): string
    {
        $this->seen[$message->identity->id][] = Actor::key($this->context->identity());

        if (is_float($message->data) || is_int($message->data)) {
            Coroutine::sleep((float) $message->data);
            $this->seen[$message->identity->id][] = Actor::key($this->context->identity());
        }

        return Actor::key($this->context->identity());
    }

    public function left(SocketClosed $closed): void
    {
        $this->closed[] = $closed->identity->id . ' closed as ' . Actor::key($this->context->identity());
    }
}
