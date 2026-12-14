<?php

declare(strict_types=1);

/**
 * A provider that serves a page and the page's socket.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Stubs;

use PHPdot\Routing\Router;
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Contract\SocketRouteProviderInterface;
use PHPdot\Routing\RouterRT\Router\RouterRT;

final class PostsRoutes implements SocketRouteProviderInterface
{
    public function routes(Router $router): void
    {
        $router->get('/posts', [PostsSocket::class, 'read'])->name('posts.index');
    }

    public function sockets(RouterRT $router): void
    {
        $router->ws('/posts/rt', static function (WsRoute $rt): void {
            $rt->on('posts.read', [PostsSocket::class, 'read']);
        })->door(SignedInDoor::class);
    }
}
