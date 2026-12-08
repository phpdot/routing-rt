<?php

declare(strict_types=1);

/**
 * One event of a socket route and the method that handles it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Channel;

final class WsEvent
{
    private bool $answers = true;

    /**
     * @param string $name
     * @param class-string $class
     * @param string $method
     */
    public function __construct(
        public readonly string $name,
        public readonly string $class,
        public readonly string $method,
    ) {}

    /**
     * Fire and forget: the page is never answered, even when it asked to be or the handler fails.
     *
     * @return self
     */
    public function noAck(): self
    {
        $this->answers = false;

        return $this;
    }

    public function answers(): bool
    {
        return $this->answers;
    }
}
