<?php

declare(strict_types=1);

/**
 * A socket whose door is not a door is closed as refused by the adapter and left in no room.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Unit;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\RouterRT\Bridge\WsServerAdapter;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\NotAControllerStub;
use PHPdot\Routing\RouterRT\Tests\Stubs\SignedInDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WsServerAdapterDoorGuardTest extends TestCase
{
    #[Test]
    public function aSocketWhoseOpenBreaksIsClosedAsFailedAndLeftInNoRoom(): void
    {
        $sender = new FakeSender();
        $hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender);
        $container = new StubContainer();
        $router = new RouterRT($container, new ResponseFactory(), $hub);
        $router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $router->ws('/rt', static function (): void {})->door(SignedInDoor::class, NotAControllerStub::class);
        $closed = [];

        try {
            new WsServerAdapter(http: $router, router: $router, hub: $hub)->handleWsOpen(
                5,
                new ServerRequest('GET', '/rt', ['Host' => 'localhost'])->withCookieParams(['user' => 'u7']),
                static fn(string $data): bool => true,
                static fn(string $data): bool => true,
                static function (int $code, string $reason) use (&$closed): bool {
                    $closed[] = [$code, $reason];

                    return true;
                },
            );
            self::fail('A misconfigured door was accepted.');
        } catch (RoutingException) {
            self::assertSame([[1011, 'failed']], $closed);
            self::assertNull($hub->socket(5));
            self::assertSame([], $hub->adapter()->roomsOf(5));
        }
    }
}
