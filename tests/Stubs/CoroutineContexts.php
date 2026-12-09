<?php

declare(strict_types=1);

/**
 * A context per Swoole coroutine, and one shared context outside any coroutine.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Container\Context\ArrayContext;
use PHPdot\Contracts\Container\ContextInterface;
use PHPdot\Contracts\Container\ContextProviderInterface;
use Swoole\Coroutine;

final class CoroutineContexts implements ContextProviderInterface
{
    /** @var array<int, ArrayContext> */
    private array $contexts = [];

    public function getContext(): ContextInterface
    {
        $id = Coroutine::getCid();

        return $this->contexts[is_int($id) ? $id : 0] ??= new ArrayContext();
    }
}
