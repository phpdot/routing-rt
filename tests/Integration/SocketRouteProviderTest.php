<?php

declare(strict_types=1);

/**
 * One provider holds every route of what it serves: the router mounts its pages, then asks it for its sockets.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Integration;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\RouteDiscovery;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\PostsRoutes;
use PHPdot\Routing\RouterRT\Tests\Stubs\SignedInDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SocketRouteProviderTest extends TestCase
{
    #[Test]
    public function aDiscoveredProviderMountsItsPagesAndItsSockets(): void
    {
        $container = new StubContainer();
        $sender = new FakeSender();
        $hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender);
        $router = new RouterRT($container, new ResponseFactory(), $hub);
        $router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $container->set(PostsRoutes::class, new PostsRoutes());
        $container->set(SignedInDoor::class, new SignedInDoor());

        new RouteDiscovery($container)->mountProviders($router, [PostsRoutes::class], 'the test');

        self::assertSame(['/posts', '/posts/rt'], array_column($router->list(), 'pattern'));
        $request = new ServerRequest('GET', '/posts/rt', ['Host' => 'localhost'])->withCookieParams(['user' => 'u7']);
        $hub->handleOpen(1, $request);
        self::assertTrue($router->dispatchWsOpen(1, $request));
    }
}
