<?php

declare(strict_types=1);

/**
 * A route provider that also registers socket routes: the router asks it for them right after its HTTP routes,
 * so one provider holds every route of what it serves.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Contract;

use PHPdot\Routing\Contract\RouteProviderInterface;
use PHPdot\Routing\RouterRT\Router\RouterRT;

interface SocketRouteProviderInterface extends RouteProviderInterface
{
    public function sockets(RouterRT $router): void;
}
