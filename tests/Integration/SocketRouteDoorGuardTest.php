<?php

declare(strict_types=1);

/**
 * A class that is not a door, registered as one, is refused at open and leaves the socket nowhere.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Integration;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\NotAControllerStub;
use PHPdot\Routing\RouterRT\Tests\Stubs\SignedInDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SocketRouteDoorGuardTest extends TestCase
{
    private RouterRT $router;

    private Hub $hub;

    protected function setUp(): void
    {
        $container = new StubContainer();
        $sender = new FakeSender();
        $this->hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender);
        $this->router = new RouterRT($container, new ResponseFactory(), $this->hub);
        $this->router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);

        $container->set(SignedInDoor::class, new SignedInDoor());
    }

    #[Test]
    public function aMisconfiguredDoorLeavesNothingBehindEither(): void
    {
        $this->router->ws('/wrong', static function (): void {})->door(SignedInDoor::class, NotAControllerStub::class);

        try {
            $this->open(1, path: '/wrong');
            self::fail('A class that is not a door was accepted.');
        } catch (RoutingException) {
            self::assertSame([], $this->hub->adapter()->roomsOf(1));
            self::assertNull($this->hub->socket(1));
        }
    }

    #[Test]
    public function aDoorMustBeADoor(): void
    {
        $this->router->ws('/wrong', static function (): void {})->door(NotAControllerStub::class);

        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage('must implement');

        $this->open(1, path: '/wrong');
    }

    /**
     * @param array<string, string> $cookies
     */
    private function open(int $fd, string $path = '/rt', array $cookies = ['user' => 'u7']): bool
    {
        $request = new ServerRequest('GET', $path, ['Host' => 'evil.example', 'Origin' => 'https://example.com'])->withCookieParams($cookies);
        $this->hub->handleOpen($fd, $request);

        return $this->router->dispatchWsOpen($fd, $request);
    }
}
