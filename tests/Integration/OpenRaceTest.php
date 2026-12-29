<?php

declare(strict_types=1);

/**
 * A frame or a close that arrives while the open is still being decided waits for the decision:
 * it never reaches a handler before the door's middleware has finished, and never at all when
 * the door refuses.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Integration;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Router\OpenGate;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\PostsSocket;
use PHPdot\Routing\RouterRT\Tests\Stubs\SlowDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;

final class OpenRaceTest extends TestCase
{
    private RouterRT $router;

    private Hub $hub;

    private PostsSocket $chat;

    private StubContainer $container;

    protected function setUp(): void
    {
        $sender = new FakeSender();
        $this->container = new StubContainer();
        $this->hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender);
        $this->router = new RouterRT($this->container, new ResponseFactory(), $this->hub);
        $this->router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $this->chat = new PostsSocket();
        $this->container->set(PostsSocket::class, $this->chat);
        $this->router->ws('/chat/{room}', static function (WsRoute $rt): void {
            $rt->on('message', [PostsSocket::class, 'read']);
            $rt->onClose([PostsSocket::class, 'left']);
        })->door(SlowDoor::class);
    }

    #[Test]
    public function aFrameSentWhileTheDoorIsDecidingNeverReachesAHandlerWhenTheDoorRefuses(): void
    {
        $this->container->set(SlowDoor::class, new SlowDoor(admits: false));
        $opened = null;

        Coroutine\run(function () use (&$opened): void {
            Coroutine::create(function () use (&$opened): void {
                $opened = $this->open(1);
            });
            Coroutine::create(function (): void {
                $this->router->dispatchWsMessage(1, '{"event":"message","data":{"text":"before auth"}}');
            });
        });

        self::assertFalse($opened);
        self::assertSame([], $this->chat->order);
    }

    #[Test]
    public function aFrameSentWhileTheDoorIsDecidingIsHandledAfterTheOpenOnceTheDoorAdmits(): void
    {
        $this->container->set(SlowDoor::class, new SlowDoor(admits: true));

        Coroutine\run(function (): void {
            Coroutine::create(fn(): bool => $this->open(1));
            Coroutine::create(function (): void {
                $this->router->dispatchWsMessage(1, '{"event":"message","data":{"text":"hi"}}');
            });
        });

        self::assertSame(['read'], $this->chat->order);
    }

    #[Test]
    public function aCloseThatArrivesWhileTheDoorIsDecidingWaitsAndThenLeavesNothingBehind(): void
    {
        $this->container->set(SlowDoor::class, new SlowDoor(admits: true));

        Coroutine\run(function (): void {
            Coroutine::create(fn(): bool => $this->open(1));
            Coroutine::create(function (): void {
                $this->router->dispatchWsClose(1);
            });
        });

        self::assertSame(['left'], $this->chat->order);
        self::assertNull($this->hub->socket(1));

        $this->router->dispatchWsMessage(1, '{"event":"message","data":{"text":"late"}}');
        self::assertSame(['left'], $this->chat->order);
    }

    #[Test]
    public function aSocketThatWentAwayWhileTheDoorWasDecidingIsNotBound(): void
    {
        $this->container->set(SlowDoor::class, new SlowDoor(admits: true));
        $opened = null;

        Coroutine\run(function () use (&$opened): void {
            Coroutine::create(function () use (&$opened): void {
                $opened = $this->open(1);
            });
            Coroutine::create(function (): void {
                $this->hub->handleClose(1);
            });
        });

        self::assertFalse($opened, 'the close gave up waiting and the socket is gone: nothing is left to admit');
        self::assertSame([], $this->chat->order);
    }

    #[Test]
    public function whatFailsAsARefusedSocketIsLetGoOfHoldsNothingBack(): void
    {
        $this->container->set(SlowDoor::class, new SlowDoor(admits: false));
        $waited = null;

        Coroutine\run(function () use (&$waited): void {
            Coroutine::create(function (): void {
                try {
                    $this->open(1);
                    self::fail('it failed');
                } catch (RuntimeException) {
                }
            });
            $this->hub->socket(1)?->onDisconnect(static fn() => throw new RuntimeException('away'));
            Coroutine::sleep(0.2);
            $began = microtime(true);
            $this->router->dispatchWsMessage(1, '{"event":"message","data":{"text":"late"}}');
            $waited = microtime(true) - $began;
        });

        self::assertLessThan(0.1, $waited, 'the open was decided');
        self::assertSame([], $this->chat->order);
        self::assertNull($this->hub->socket(1));
    }

    #[Test]
    public function aNewConnectionOnTheSameFdNeverInheritsAnEarlierConnectionsBinding(): void
    {
        $this->container->set(SlowDoor::class, new SlowDoor(admits: true));

        Coroutine\run(function (): void {
            Coroutine::create(fn(): bool => $this->open(1));
            Coroutine::create(function (): void {
                $this->hub->handleClose(1);
                $this->hub->handleOpen(1, new ServerRequest('GET', '/chat/general', ['Host' => 'localhost']));
            });
        });

        $this->router->dispatchWsMessage(1, '{"event":"message","data":{"text":"as somebody else"}}');

        self::assertSame([], $this->chat->order, 'the second connection was never admitted by any door');
    }

    #[Test]
    public function anEarlierOpensDecisionDoesNotReleaseALaterOpensGate(): void
    {
        $gate = new OpenGate(within: 0.05);
        $waited = 0.0;

        Coroutine\run(static function () use ($gate, &$waited): void {
            $first = $gate->opening(1);
            $gate->opening(1);
            $gate->decided(1, $first);
            $from = microtime(true);
            $gate->await(1);
            $waited = microtime(true) - $from;
        });

        self::assertGreaterThanOrEqual(0.04, $waited, 'the later open is still undecided');
    }

    #[Test]
    public function anOpenThatIsNeverDecidedIsNotWaitedForForever(): void
    {
        $gate = new OpenGate(within: 0.05);
        $waited = 0.0;

        Coroutine\run(static function () use ($gate, &$waited): void {
            $gate->opening(1);
            $from = microtime(true);
            $gate->await(1);
            $waited = microtime(true) - $from;
        });

        self::assertGreaterThanOrEqual(0.04, $waited);
        self::assertLessThan(0.5, $waited);
    }

    #[Test]
    public function aDecidedOpenHoldsNothingBack(): void
    {
        $gate = new OpenGate();
        $waited = 1.0;

        Coroutine\run(static function () use ($gate, &$waited): void {
            $gate->decided(1, $gate->opening(1));
            $from = microtime(true);
            $gate->await(1);
            $gate->await(2);
            $waited = microtime(true) - $from;
        });

        self::assertLessThan(0.05, $waited);
    }

    #[Test]
    public function outsideACoroutineNothingWaits(): void
    {
        $router = new RouterRT($this->container, new ResponseFactory(), $this->hub);
        $router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $router->ws('/chat/{room}', static function (WsRoute $rt): void {
            $rt->on('message', [PostsSocket::class, 'read']);
        });

        $request = new ServerRequest('GET', '/chat/general', ['Host' => 'localhost']);
        $this->hub->handleOpen(2, $request);

        self::assertTrue($router->dispatchWsOpen(2, $request));
        $router->dispatchWsMessage(2, '{"event":"message","data":{"text":"hi"}}');

        self::assertSame(['read'], $this->chat->order);
    }

    private function open(int $fd): bool
    {
        $request = new ServerRequest('GET', '/chat/general', ['Host' => 'localhost']);
        $this->hub->handleOpen($fd, $request);

        return $this->router->dispatchWsOpen($fd, $request);
    }
}
