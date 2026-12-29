<?php

declare(strict_types=1);

/**
 * With the msgpack encoding the router reads packed frames and every answer (ready, ack, pong) leaves packed, in a
 * binary frame; a JSON frame is then not a frame.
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
use PHPdot\Realtime\Sender\ProcessSender;
use PHPdot\Realtime\Wire;
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\PostsSocket;
use PHPdot\Routing\RouterRT\Tests\Stubs\RecordingTracer;
use PHPdot\Routing\RouterRT\Tests\Stubs\SignedInDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MsgpackLineTest extends TestCase
{
    private FakeSender $sockets;

    private Hub $hub;

    private RouterRT $router;

    private PostsSocket $posts;


    protected function setUp(): void
    {
        $container = new StubContainer();
        $this->sockets = new FakeSender();
        $sender = new ProcessSender(new Wire('msgpack'));
        $sender->reach($this->sockets);
        $this->hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender, new Wire('msgpack'));
        $this->router = new RouterRT($container, new ResponseFactory(), $this->hub);
        $this->router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $this->posts = new PostsSocket();
        $container->set(PostsSocket::class, $this->posts);
        $container->set(SignedInDoor::class, new SignedInDoor());
        $container->set(TracerInterface::class, new RecordingTracer());

        $this->router->ws('/rt', static function (WsRoute $rt): void {
            $rt->on('posts.read', [PostsSocket::class, 'read']);
        })->door(SignedInDoor::class);

        $request = new ServerRequest('GET', '/rt', ['Host' => 'example.com', 'Origin' => 'https://example.com'])->withCookieParams(['user' => 'u7']);
        $this->hub->handleOpen(1, $request);
        self::assertTrue($this->router->dispatchWsOpen(1, $request));
    }

    #[Test]
    public function readyAckAndPongLeavePackedInBinaryFrames(): void
    {
        $this->router->dispatchWsMessage(1, self::packed(['event' => 'posts.read', 'data' => ['id' => 'p1'], 'ack' => 4]));
        $this->router->dispatchWsMessage(1, self::packed(['event' => 'ping']));

        $frames = array_map(static fn(string $frame): mixed => self::unpacked($frame), $this->sockets->sent[1] ?? []);

        self::assertSame([true, true, true], $this->sockets->binary[1] ?? []);
        self::assertSame(['ready', 'ack', 'pong'], array_map(static fn(mixed $frame): mixed => is_array($frame) ? $frame['event'] ?? null : null, $frames));
        self::assertSame(4, is_array($frames[1]) && is_array($frames[1]['data'] ?? null) ? $frames[1]['data']['ack'] ?? null : null);
        self::assertSame(['id' => 'p1'], $this->posts->messages[0]->data);
    }

    #[Test]
    public function aJsonFrameIsNotAFrameOnAMsgpackLine(): void
    {
        $this->router->dispatchWsMessage(1, '{"event":"ping"}');

        self::assertCount(1, $this->sockets->sent[1] ?? [], 'only ready');
    }

    private static function packed(mixed $value): string
    {
        return msgpack_pack($value);
    }

    private static function unpacked(string $bytes): mixed
    {
        return msgpack_unpack($bytes);
    }
}
