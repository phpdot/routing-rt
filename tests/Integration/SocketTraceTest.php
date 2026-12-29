<?php

declare(strict_types=1);

/**
 * Every message of a socket is its own span in the trace the socket was opened in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Integration;

use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Contracts\Logs\TraceKernelInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Logs\WriterInterface;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPdot\Logs\TraceKernel;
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

final class SocketTraceTest extends TestCase
{
    private const string TRACE = '0af7651916cd43dd8448eb211c80319c';

    private Hub $hub;

    private RouterRT $router;

    /** @var object{records: list<array<string, mixed>>}&WriterInterface */
    private WriterInterface $written;

    protected function setUp(): void
    {
        $this->written = new class implements WriterInterface {
            /** @var list<array<string, mixed>> */
            public array $records = [];

            public function write(array $record): void
            {
                $this->records[] = $record;
            }
        };

        $scope = new ScopeManager(new ArrayContextProvider());
        $container = new StubContainer();
        $sender = new FakeSender();
        $this->hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender);
        $this->router = new RouterRT($container, new ResponseFactory(), $this->hub);
        $this->router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);

        $container->set(PostsSocket::class, new PostsSocket());
        $container->set(TracerInterface::class, new CoreTracer($scope, $this->written));
        $container->set(TraceKernelInterface::class, new TraceKernel($scope, $this->written));

        $this->router->ws('/rt', static function (WsRoute $rt): void {
            $rt->on('posts.read', [PostsSocket::class, 'read']);
            $rt->on('posts.breaks', [PostsSocket::class, 'breaks']);
            $rt->onClose([PostsSocket::class, 'left']);
        });
    }

    #[Test]
    public function everyMessageIsItsOwnSpanInTheTraceTheSocketWasOpenedIn(): void
    {
        $this->open(1, ['traceparent' => '00-' . self::TRACE . '-b7ad6b7169203331-01']);
        $this->send(1, 'posts.read', 7);
        $this->send(1, 'posts.read', 8);
        $this->router->dispatchWsClose(1);

        $spans = $this->spans();

        self::assertSame(['socket open', 'socket posts.read', 'socket posts.read', 'socket close'], array_column($spans, 'name'));
        self::assertSame([self::TRACE, self::TRACE, self::TRACE, self::TRACE], array_column($spans, 'trace_id'));
        $spanIds = array_column($spans, 'span_id');
        self::assertContainsOnlyString($spanIds);
        self::assertCount(4, array_unique($spanIds));
        self::assertSame($spans[0]['span_id'], $spans[1]['parent_span_id']);
        self::assertSame($spans[0]['span_id'], $spans[2]['parent_span_id']);
        self::assertSame($spans[0]['span_id'], $spans[3]['parent_span_id']);
    }

    #[Test]
    public function aSocketOpenedWithoutATraceStartsItsOwnAndTwoSocketsNeverShareOne(): void
    {
        $this->open(1);
        $this->open(2);
        $this->send(1, 'posts.read', 7);
        $this->send(2, 'posts.read', 7);

        $spans = $this->spans();

        self::assertSame($spans[0]['trace_id'], $spans[2]['trace_id']);
        self::assertSame($spans[1]['trace_id'], $spans[3]['trace_id']);
        self::assertNotSame($spans[0]['trace_id'], $spans[1]['trace_id']);
    }

    #[Test]
    public function aMessageThatFailsEndsItsSpanInErrorAndIsLoggedInTheSocketsTrace(): void
    {
        $this->open(1, ['traceparent' => '00-' . self::TRACE . '-b7ad6b7169203331-01']);
        $this->send(1, 'posts.breaks', null, 4);

        $spans = $this->spans();
        $logs = array_values(array_filter($this->written->records, static fn(array $record): bool => $record['type'] === 'log'));

        self::assertSame('socket posts.breaks', $spans[1]['name']);
        self::assertSame('error', $spans[1]['status']);
        self::assertCount(1, $logs);
        self::assertSame(self::TRACE, $logs[0]['trace_id']);
    }

    #[Test]
    public function anEventNobodyRegisteredIsNamedUnknownNeverByWhatThePageSent(): void
    {
        $this->open(1);
        $this->send(1, 'anything.the.page.likes', null, 4);
        $this->send(1, 'ping', null);

        self::assertSame(['socket open', 'socket unknown event'], array_column($this->spans(), 'name'));
    }

    /**
     * @param array<string, string> $headers
     */
    private function open(int $fd, array $headers = []): void
    {
        $request = new ServerRequest('GET', '/rt', ['Host' => 'example.com'] + $headers);
        $this->hub->handleOpen($fd, $request);

        self::assertTrue($this->router->dispatchWsOpen($fd, $request));
    }

    private function send(int $fd, string $event, mixed $data, int|null $ack = null): void
    {
        $this->router->dispatchWsMessage($fd, json_encode(['event' => $event, 'data' => $data] + ($ack === null ? [] : ['ack' => $ack]), JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function spans(): array
    {
        return array_values(array_filter($this->written->records, static fn(array $record): bool => $record['type'] === 'span'));
    }
}
