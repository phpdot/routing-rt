<?php

declare(strict_types=1);

/**
 * The as-of question is one message: each collection the route has a method for gets its own part of it, and the
 * answer holds each one's records by collection.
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
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\NarrowingMessageMiddleware;
use PHPdot\Routing\RouterRT\Tests\Stubs\PostsSocket;
use PHPdot\Routing\RouterRT\Tests\Stubs\RecordingMessageMiddleware;
use PHPdot\Routing\RouterRT\Tests\Stubs\RecordsAsOf;
use PHPdot\Routing\RouterRT\Tests\Stubs\RefusingMessageMiddleware;
use PHPdot\Routing\RouterRT\Tests\Stubs\SignedInDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AsOfTest extends TestCase
{
    private RouterRT $router;

    private StubContainer $container;

    private Hub $hub;

    private FakeSender $sender;

    private RecordsAsOf $records;

    private RecordingMessageMiddleware $middleware;

    private NarrowingMessageMiddleware $narrowing;

    private WsRoute $route;

    protected function setUp(): void
    {
        $this->container = new StubContainer();
        $this->sender = new FakeSender();
        $this->hub = new Hub(new TableAdapter($this->sender, 64, 64, maxDepartures: 64), $this->sender);
        $this->router = new RouterRT($this->container, new ResponseFactory(), $this->hub);
        $this->router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $this->records = new RecordsAsOf();
        $this->middleware = new RecordingMessageMiddleware();
        $this->container->set(RecordsAsOf::class, $this->records);
        $this->container->set(SignedInDoor::class, new SignedInDoor());
        $this->container->set(RecordingMessageMiddleware::class, $this->middleware);
        $this->container->set(NarrowingMessageMiddleware::class, $this->narrowing = new NarrowingMessageMiddleware());
        $this->container->set(RefusingMessageMiddleware::class, new RefusingMessageMiddleware());

        $this->route = $this->router->ws('/rt', static function (WsRoute $rt): void {
            $rt->asOf('blog.posts', [RecordsAsOf::class, 'posts']);
            $rt->asOf('blog.comments', [RecordsAsOf::class, 'comments']);
        })->door(SignedInDoor::class)->middleware(RecordingMessageMiddleware::class);
        $this->router->ws('/refusing', static function (WsRoute $rt): void {
            $rt->asOf('blog.posts', [RecordsAsOf::class, 'posts']);
            $rt->asOf('blog.notes', [RecordsAsOf::class, 'refused']);
        })->door(SignedInDoor::class);
        $this->router->ws('/shut', static function (WsRoute $rt): void {
            $rt->asOf('blog.posts', [RecordsAsOf::class, 'posts']);
        })->door(SignedInDoor::class)->middleware(RefusingMessageMiddleware::class);
        $this->router->ws('/narrowed', static function (WsRoute $rt): void {
            $rt->asOf('blog.posts', [RecordsAsOf::class, 'posts']);
            $rt->asOf('blog.comments', [RecordsAsOf::class, 'comments']);
        })->door(SignedInDoor::class)->middleware(NarrowingMessageMiddleware::class);
        $this->router->ws('/plain', static function (): void {})->door(SignedInDoor::class);

        $this->open(1);
    }

    #[Test]
    public function eachCollectionGetsItsOwnPartAndTheAnswerHoldsTheirRecords(): void
    {
        $this->ask(1, ['blog.posts' => [['p1', '2026-01-01T00:00:00.000000Z']], 'blog.comments' => [['c1', '2026-01-02T00:00:00.000000Z']]]);

        self::assertSame(['ack' => 9, 'result' => ['blog.posts' => [['id' => 'p1', 'title' => 'Changed since']], 'blog.comments' => []]], $this->lastAck(1));
        self::assertSame([[['p1', '2026-01-01T00:00:00.000000Z']], [['c1', '2026-01-02T00:00:00.000000Z']]], array_map(static fn($message): mixed => $message->data, $this->records->asked));
        self::assertSame(['live.as_of', 'live.as_of'], array_map(static fn($message): string => $message->event, $this->records->asked));
        self::assertSame('u7', $this->records->asked[0]->identity->id);
    }

    #[Test]
    public function aCollectionThePageDidNotAskAboutIsNeverAsked(): void
    {
        $this->ask(1, ['blog.posts' => []]);

        self::assertSame(['blog.posts'], array_keys((array) ($this->lastAck(1)['result'] ?? [])));
        self::assertCount(1, $this->records->asked);
    }

    #[Test]
    public function aCollectionNobodyAnswersForIsLeftOut(): void
    {
        $this->ask(1, ['blog.posts' => [], 'shop.orders' => [['o1', '2026-01-01T00:00:00.000000Z']]]);

        self::assertSame(['blog.posts'], array_keys((array) ($this->lastAck(1)['result'] ?? [])));
    }

    #[Test]
    public function theQuestionRunsOnceThroughTheRoutesMessageMiddlewareHoweverManyItNames(): void
    {
        $this->ask(1, ['blog.posts' => [], 'blog.comments' => []]);

        self::assertSame(['before:live.as_of', 'after:live.as_of'], $this->middleware->order);
        self::assertCount(2, $this->records->asked);
    }

    #[Test]
    public function aQuestionThatNamesNoneOfTheRoutesCollectionsIsAnsweredWithNothingAndAsksNobody(): void
    {
        $this->ask(1, ['shop.orders' => []]);

        self::assertSame([], $this->lastAck(1)['result'] ?? null);
        self::assertSame([], $this->middleware->order);
    }

    #[Test]
    public function whatTheMiddlewareRefusesIsTheWholeAnswer(): void
    {
        $this->open(4, '/shut');
        $this->ask(4, ['blog.posts' => []]);

        self::assertArrayHasKey('errors', $this->lastAck(4));
        self::assertSame([], $this->records->asked);
    }

    #[Test]
    public function onlyWhatTheMiddlewareLetsThroughIsAsked(): void
    {
        $this->open(5, '/narrowed');
        $this->narrowing->instead = ['blog.posts' => ['theirs']];
        $this->ask(5, ['blog.posts' => ['asked'], 'blog.comments' => []]);

        self::assertSame(['blog.posts'], array_keys((array) ($this->lastAck(5)['result'] ?? [])));
        self::assertSame([['theirs']], array_map(static fn($message): mixed => $message->data, $this->records->asked));

        $this->narrowing->instead = null;
        $this->ask(5, ['blog.posts' => ['asked']]);

        self::assertSame([], $this->lastAck(5)['result'] ?? null);
        self::assertCount(1, $this->records->asked);
    }

    #[Test]
    public function oneMethodsErrorBagAnswersTheWholeQuestion(): void
    {
        $this->open(2, '/refusing');
        $this->ask(2, ['blog.posts' => [], 'blog.notes' => []]);

        $ack = $this->lastAck(2);
        self::assertArrayNotHasKey('result', $ack);
        self::assertIsArray($ack['errors']);
    }

    #[Test]
    public function aQuestionThatIsNotAMapOrARouteWithNoMethodsIsAnsweredAsUnknown(): void
    {
        $this->ask(1, 'everything');
        self::assertArrayHasKey('errors', $this->lastAck(1));

        $this->open(3, '/plain');
        $this->ask(3, ['blog.posts' => []]);
        self::assertArrayHasKey('errors', $this->lastAck(3));
    }

    #[Test]
    public function theNameIsReservedAndACollectionHasOneMethod(): void
    {
        foreach ([static fn(WsRoute $rt): mixed => $rt->on('live.as_of', [PostsSocket::class, 'read']), static fn(WsRoute $rt): mixed => $rt->asOf('blog.posts', [RecordsAsOf::class, 'posts']), static fn(WsRoute $rt): mixed => $rt->asOf('', [RecordsAsOf::class, 'posts'])] as $registering) {
            try {
                $registering($this->route);
                self::fail('It was registered.');
            } catch (RoutingException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function open(int $fd, string $path = '/rt'): void
    {
        $request = new ServerRequest('GET', $path, ['Host' => 'localhost'])->withCookieParams(['user' => 'u7']);
        $this->hub->handleOpen($fd, $request);
        self::assertTrue($this->router->dispatchWsOpen($fd, $request));
    }

    private function ask(int $fd, mixed $data): void
    {
        $this->router->dispatchWsMessage($fd, json_encode(['event' => 'live.as_of', 'data' => $data, 'ack' => 9], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function lastAck(int $fd): array
    {
        $frame = json_decode(array_last($this->sender->sent[$fd] ?? []) ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($frame);
        self::assertSame('ack', $frame['event'] ?? null);
        self::assertIsArray($frame['data']);

        return $frame['data'];
    }
}
