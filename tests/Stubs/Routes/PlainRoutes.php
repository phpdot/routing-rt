<?php

declare(strict_types=1);

/**
 * The project's one directory of route providers, with nothing of the router that serves sockets in it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs\Routes;

use PHPdot\Routing\Contract\RouteProviderInterface;
use PHPdot\Routing\Router;

final class PlainRoutes implements RouteProviderInterface
{
    public function routes(Router $router): void
    {
        $router->addRoute('GET', '/plain', static fn(): string => 'plain')->name('plain');
    }
}
