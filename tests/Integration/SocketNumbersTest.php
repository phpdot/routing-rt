<?php

declare(strict_types=1);

/**
 * Every message of a socket is counted among the worker's numbers, one the server failed as failed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Integration;

use Closure;
use PHPdot\Contracts\Server\WorkerNumbersInterface;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\PostsSocket;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SocketNumbersTest extends TestCase
{
    #[Test]
    public function aMessageIsCountedByItsNameAndOneTheServerFailedAsFailed(): void
    {
        $numbers = new class implements WorkerNumbersInterface {
            /**
             * @var list<array{string, string, bool}>
             */
            public array $handled = [];

            public function source(string $name, Closure $numbers): void {}

            public function handled(string $kind, string $what, float $seconds, bool $failed): void
            {
                $this->handled[] = [$kind, $what, $failed];
            }
        };

        $container = new StubContainer();
        $container->set(PostsSocket::class, new PostsSocket());
        $container->set(WorkerNumbersInterface::class, $numbers);
        $sender = new FakeSender();
        $hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender);
        $router = new RouterRT($container, new ResponseFactory(), $hub);
        $router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $router->ws('/rt', static function (WsRoute $rt): void {
            $rt->on('posts.read', [PostsSocket::class, 'read']);
            $rt->on('posts.breaks', [PostsSocket::class, 'breaks']);
        });

        $request = new ServerRequest('GET', '/rt', ['Host' => 'example.com']);
        $hub->handleOpen(1, $request);
        self::assertTrue($router->dispatchWsOpen(1, $request));

        foreach (['posts.read', 'posts.breaks', 'nothing.known', 'ping'] as $event) {
            $router->dispatchWsMessage(1, (string) json_encode(['event' => $event, 'data' => 7]));
        }

        self::assertSame([
            ['message', 'socket posts.read', false],
            ['message', 'socket posts.breaks', true],
            ['message', 'socket unknown event', false],
        ], $numbers->handled);
    }
}
