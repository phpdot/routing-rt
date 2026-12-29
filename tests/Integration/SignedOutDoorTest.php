<?php

declare(strict_types=1);

/**
 * A door that finds nobody signed in throws what an HTTP request would answer 401 with; the socket is closed with
 * 4401, so the page asks its reader to sign in again, while every other refusal stays 4403.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Integration;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\RouterRT\Bridge\WsServerAdapter;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\RecordingTracer;
use PHPdot\Routing\RouterRT\Tests\Stubs\RefusingDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\SignedInDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\SignedOutDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPdot\Routing\RouterRT\Tests\Stubs\ThrowingDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\UnbuildableDoor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SignedOutDoorTest extends TestCase
{
    private Hub $hub;

    private RouterRT $router;

    private RecordingTracer $tracer;

    protected function setUp(): void
    {
        $sender = new FakeSender();
        $container = new StubContainer();
        $this->tracer = new RecordingTracer();
        $this->hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender);
        $this->router = new RouterRT($container, new ResponseFactory(), $this->hub);
        $this->router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);

        foreach ([SignedOutDoor::class => new SignedOutDoor(), ThrowingDoor::class => new ThrowingDoor(), RefusingDoor::class => new RefusingDoor(), SignedInDoor::class => new SignedInDoor()] as $id => $door) {
            $container->set($id, $door);
        }

        $container->set(TracerInterface::class, $this->tracer);

        $this->router->ws('/signed-out', static function (): void {})->door(SignedInDoor::class, SignedOutDoor::class);
        $this->router->ws('/broken', static function (): void {})->door(ThrowingDoor::class);
        $this->router->ws('/unbuildable', static function (): void {})->door(SignedInDoor::class, UnbuildableDoor::class);
        $this->router->ws('/closed', static function (): void {})->door(RefusingDoor::class);
        $this->router->ws('/open', static function (): void {})->door(SignedInDoor::class);
    }

    #[Test]
    public function nobodySignedInClosesTheSocketWith4401AndLeavesNothingBehind(): void
    {
        self::assertSame([[4401, 'signed out']], $this->open(3, '/signed-out'));
        self::assertNull($this->hub->socket(3));
        self::assertSame([], $this->hub->adapter()->roomsOf(3));
    }

    #[Test]
    public function itIsLoggedAsARefusalNeverAsAFailedDoor(): void
    {
        $this->open(3, '/signed-out');

        self::assertSame(['realtime.refused'], array_column($this->tracer->logs, 'message'));
        self::assertSame('not_signed_in', $this->tracer->logs[0]['context']['reason']);
    }

    #[Test]
    public function everyOtherRefusalStays4403(): void
    {
        self::assertSame([[4403, 'refused']], $this->open(5, '/closed'));
        self::assertSame([[4403, 'refused']], $this->open(6, '/nowhere'));
    }

    #[Test]
    public function aDoorThatFailedLetsNobodyInAndThePageMayTryAgain(): void
    {
        self::assertSame([[1011, 'failed']], $this->open(4, '/broken'));
        self::assertNull($this->hub->socket(4));
        self::assertSame(['realtime.door_failed', 'realtime.refused'], array_column($this->tracer->logs, 'message'));
    }

    /**
     * As one whose database connection was waited for in vain: it fails before it can be asked anything.
     */
    #[Test]
    public function aDoorThatCannotBeBuiltFailsAsOneThatThrows(): void
    {
        self::assertSame([[1011, 'failed']], $this->open(4, '/unbuildable'));
        self::assertNull($this->hub->socket(4));
        self::assertSame([], $this->hub->adapter()->roomsOf(4), 'what the door before it gave goes too');
        self::assertSame(['realtime.door_failed', 'realtime.refused'], array_column($this->tracer->logs, 'message'));
    }

    #[Test]
    public function theCodeBelongsToOneOpenOnly(): void
    {
        $this->open(3, '/signed-out');

        self::assertSame([], $this->open(3, '/open'), 'the same descriptor admitted later');
        self::assertSame(RouterRT::REFUSED, $this->router->refusedWith(3));
    }

    /**
     * @return list<array{int, string}>
     */
    private function open(int $fd, string $path): array
    {
        $closed = [];

        new WsServerAdapter(http: $this->router, router: $this->router, hub: $this->hub)->handleWsOpen(
            $fd,
            new ServerRequest('GET', $path, ['Host' => 'localhost'])->withCookieParams(['user' => 'u7']),
            static fn(string $data): bool => true,
            static fn(string $data): bool => true,
            static function (int $code, string $reason) use (&$closed): bool {
                $closed[] = [$code, $reason];

                return true;
            },
        );

        return $closed;
    }
}
