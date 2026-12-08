<?php

declare(strict_types=1);

/**
 * Holds back whatever arrives for a socket while its open is still being decided.
 *
 * Deciding an open can yield — a middleware that reads a database does — and the transport
 * delivers the socket's first frames, or its close, meanwhile. Those wait here until the open is
 * decided, for a bounded time, so nothing is handled for a socket nobody has admitted yet.
 * Outside a coroutine nothing can arrive meanwhile, so nothing waits.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Router;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

final class OpenGate
{
    /**
     * @var array<int, Channel<mixed>>
     */
    private array $undecided = [];

    /**
     * @param float $within Seconds a frame or close waits for the decision before going on without it
     */
    public function __construct(
        private readonly float $within = 10.0,
    ) {}

    public function opening(int $fd): void
    {
        if (extension_loaded('swoole') && Coroutine::getCid() > 0) {
            $this->undecided[$fd] = new Channel(1);
        }
    }

    public function decided(int $fd): void
    {
        $channel = $this->undecided[$fd] ?? null;
        unset($this->undecided[$fd]);
        $channel?->close();
    }

    public function await(int $fd): void
    {
        ($this->undecided[$fd] ?? null)?->pop($this->within);
    }
}
