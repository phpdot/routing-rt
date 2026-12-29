<?php

declare(strict_types=1);

/**
 * A socket route is a door and a set of events: doors decide once who may open the socket,
 * every message goes to the method registered for its event, and what the method returns is
 * what the page is answered with.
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
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Message\Throttle;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\PostsSocket;
use PHPdot\Routing\RouterRT\Tests\Stubs\RecordingMessageMiddleware;
use PHPdot\Routing\RouterRT\Tests\Stubs\RecordingTracer;
use PHPdot\Routing\RouterRT\Tests\Stubs\RefusingDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\SignedInDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPdot\Routing\RouterRT\Tests\Stubs\ThrowingDoor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SocketRouteTest extends TestCase
{
    private RouterRT $router;

    private StubContainer $container;

    private Hub $hub;

    private FakeSender $sender;

    private PostsSocket $posts;

    private SignedInDoor $door;

    private RecordingMessageMiddleware $middleware;

    private RecordingTracer $tracer;

    private WsRoute $route;

    protected function setUp(): void
    {
        $this->container = new StubContainer();
        $this->sender = new FakeSender();
        $this->hub = new Hub(new TableAdapter($this->sender, 64, 64, maxDepartures: 64), $this->sender);
        $this->router = new RouterRT($this->container, new ResponseFactory(), $this->hub);
        $this->router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);

        $this->posts = new PostsSocket();
        $this->door = new SignedInDoor();
        $this->middleware = new RecordingMessageMiddleware();
        $this->tracer = new RecordingTracer();
        $this->container->set(PostsSocket::class, $this->posts);
        $this->container->set(SignedInDoor::class, $this->door);
        $this->container->set(RecordingMessageMiddleware::class, $this->middleware);
        $this->container->set(TracerInterface::class, $this->tracer);

        $this->route = $this->router->ws('/rt', static function (WsRoute $rt): void {
            $rt->on('posts.read', [PostsSocket::class, 'read']);
            $rt->on('posts.typing', [PostsSocket::class, 'typing'])->noAck();
            $rt->on('posts.missing', [PostsSocket::class, 'missing']);
            $rt->on('posts.breaks', [PostsSocket::class, 'breaks']);
            $rt->on('posts.breaks.quietly', [PostsSocket::class, 'breaks'])->noAck();
            $rt->on('posts.unencodable', [PostsSocket::class, 'unencodable']);
        })->door(SignedInDoor::class);
    }

    #[Test]
    public function anAdmittedSocketIsToldItIsReady(): void
    {
        self::assertTrue($this->open(1));
        self::assertSame([['event' => 'ready', 'data' => null]], $this->frames(1));
    }

    #[Test]
    public function aDoorRefusesWithAReasonThatIsLoggedAndNeverSentToTheClient(): void
    {
        self::assertFalse($this->open(1, cookies: []));

        self::assertSame([], $this->frames(1));
        self::assertSame(
            [['channel' => 'security', 'level' => 'notice', 'message' => 'realtime.refused', 'context' => ['reason' => 'not_signed_in', 'origin' => 'https://example.com', 'path' => '/rt']]],
            $this->tracer->logs,
        );
    }

    #[Test]
    public function aPathThatIsNotASocketRouteIsRefused(): void
    {
        self::assertFalse($this->open(1, path: '/somewhere-else'));
        self::assertSame('not_the_socket_path', $this->tracer->logs[0]['context']['reason']);
        self::assertSame(0, $this->door->asked);
    }

    #[Test]
    public function doorsAreAskedInOrderAndTheFirstRefusalEndsIt(): void
    {
        $this->router->ws('/closed', static function (): void {})->door(RefusingDoor::class, SignedInDoor::class);

        self::assertFalse($this->open(1, path: '/closed'));
        self::assertSame('nobody_gets_in', $this->tracer->logs[0]['context']['reason']);
        self::assertSame(0, $this->door->asked);
    }

    #[Test]
    public function aRefusedSocketsFramesReachNoHandler(): void
    {
        $this->open(1, cookies: []);
        $this->send(1, 'posts.read', 'p1', ack: 1);

        self::assertSame([], $this->posts->messages);
        self::assertSame([], $this->frames(1));
    }

    #[Test]
    public function aSocketRefusedByALaterDoorKeepsNothingAnEarlierDoorGaveIt(): void
    {
        $this->router->ws('/half', static function (): void {})->door(SignedInDoor::class, RefusingDoor::class);

        self::assertFalse($this->open(1, path: '/half'));

        self::assertSame(1, $this->door->asked, 'the first door admitted it and seated it in a room');
        self::assertSame([], $this->hub->adapter()->roomsOf(1));
        self::assertNull($this->hub->socket(1));

        $this->hub->to('u:u7')->emit('private', ['for' => 'u7']);
        self::assertSame([], $this->frames(1), 'a refused socket hears nothing meant for the room it was briefly in');
    }

    #[Test]
    public function aDoorThatThrowsRefusesTheSocketAndLeavesNothingBehind(): void
    {
        $this->container->set(ThrowingDoor::class, new ThrowingDoor());
        $this->router->ws('/broken', static function (): void {})->door(SignedInDoor::class, ThrowingDoor::class);

        self::assertFalse($this->open(1, path: '/broken'));

        self::assertSame([], $this->hub->adapter()->roomsOf(1));
        self::assertNull($this->hub->socket(1));
        self::assertSame(['realtime.door_failed', 'realtime.refused'], array_column($this->tracer->logs, 'message'));
        self::assertSame('door_failed', $this->tracer->logs[1]['context']['reason']);
    }

    #[Test]
    public function aMessageReachesTheMethodRegisteredForItsEventWithTheSocketsIdentity(): void
    {
        $this->open(1);
        $this->send(1, 'posts.read', 'p1');

        self::assertCount(1, $this->posts->messages);
        $message = $this->posts->messages[0];
        self::assertSame('posts.read', $message->event);
        self::assertSame('p1', $message->data, 'a scalar reaches the handler as it was sent');
        self::assertSame($this->hub->socket(1), $message->socket);
        self::assertSame('u7', $message->identity->id);
        self::assertSame('w1', $message->identity->attribute('workspace_id'));
        self::assertSame([], $message->params);
    }

    #[Test]
    public function dataOfAnyJsonTypeReachesTheHandler(): void
    {
        $this->open(1);

        foreach ([['a' => 1], [1, 2, 3], 42, true, null] as $data) {
            $this->send(1, 'posts.read', $data);
        }

        self::assertSame([['a' => 1], [1, 2, 3], 42, true, null], array_map(static fn($m): mixed => $m->data, $this->posts->messages));
    }

    #[Test]
    public function routeParametersReachTheDoorAndEveryMessage(): void
    {
        $this->router->ws('/rt/guest/{app}', static function (WsRoute $rt): void {
            $rt->on('posts.read', [PostsSocket::class, 'read']);
        })->door(SignedInDoor::class)->where('app', 'alpha');

        self::assertTrue($this->open(2, path: '/rt/guest/meet'));
        $this->send(2, 'posts.read', 1);

        self::assertSame(['app' => 'meet'], $this->posts->messages[0]->params);
        self::assertSame('meet', $this->posts->messages[0]->identity->attribute('app'));
        self::assertFalse($this->open(3, path: '/rt/guest/123'), 'the where() constraint holds');
    }

    #[Test]
    public function aSocketNoDoorIdentifiedIsTheGuest(): void
    {
        $this->router->ws('/public', static function (WsRoute $rt): void {
            $rt->on('posts.read', [PostsSocket::class, 'read']);
        });

        self::assertTrue($this->open(4, path: '/public', cookies: []));
        $this->send(4, 'posts.read', 1);

        self::assertSame('guest', $this->posts->messages[0]->identity->id);
    }

    #[Test]
    public function whatTheHandlerReturnsIsTheAck(): void
    {
        $this->open(1);
        $this->send(1, 'posts.read', 'p1', ack: 7);

        self::assertSame(['event' => 'ack', 'data' => ['ack' => 7, 'result' => ['id' => 'p1', 'title' => 'A post']]], $this->lastFrame(1));
    }

    #[Test]
    public function withoutAnAckIdNothingIsAnswered(): void
    {
        $this->open(1);
        $this->send(1, 'posts.read', 'p1');

        self::assertCount(1, $this->frames(1), 'only ready');
    }

    #[Test]
    public function aSocketRouteCannotBeRegisteredBeforeTheApplicationGaveItsErrorCodes(): void
    {
        $router = new RouterRT($this->container, new ResponseFactory(), $this->hub);

        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage('wsErrors()');

        $router->ws('/rt', static function (): void {});
    }

    #[Test]
    public function thePageIsAnsweredWithTheCodesTheApplicationGave(): void
    {
        $this->open(1);
        $this->send(1, 'posts.nothing', null, ack: 9);
        $unknownAck = $this->lastFrame(1)['data'];
        self::assertIsArray($unknownAck);
        self::assertIsArray($unknownAck['errors']);
        $unknown = $unknownAck['errors'][0];
        self::assertIsArray($unknown);
        $this->send(1, 'posts.breaks', null, ack: 10);
        $failedAck = $this->lastFrame(1)['data'];
        self::assertIsArray($failedAck);
        self::assertIsArray($failedAck['errors']);
        $failed = $failedAck['errors'][0];
        self::assertIsArray($failed);

        self::assertSame(AppErrors::EVENT_UNKNOWN->value, $unknown['code']);
        self::assertSame(AppErrors::FAILED->value, $failed['code']);
    }

    #[Test]
    public function anErrorBagIsAnsweredAsTheErrorsList(): void
    {
        $this->open(1);
        $this->send(1, 'posts.missing', 'p1', ack: 3);

        $ack = $this->lastFrame(1)['data'];
        self::assertIsArray($ack);
        self::assertIsArray($ack['errors']);
        self::assertIsArray($ack['errors'][0]);
        self::assertSame(3, $ack['ack']);
        self::assertArrayNotHasKey('result', $ack);
        self::assertSame('S0000001', $ack['errors'][0]['code']);
        self::assertSame('post', $ack['errors'][0]['context']);
    }

    #[Test]
    public function anEventNobodyRegisteredIsAnsweredSoThePageNeverHangs(): void
    {
        $this->open(1);
        $this->send(1, 'posts.nothing', null, ack: 9);

        $ack = $this->lastFrame(1)['data'];
        self::assertIsArray($ack);
        self::assertIsArray($ack['errors']);
        self::assertIsArray($ack['errors'][0]);
        self::assertSame(9, $ack['ack']);
        self::assertSame(['S0000001'], array_column($ack['errors'], 'code'));
        self::assertIsString($ack['errors'][0]['type']);
        self::assertSame('NOT_FOUND', strtoupper($ack['errors'][0]['type']));
    }

    #[Test]
    public function aHandlerThatThrowsIsAnsweredAsFailedAndLoggedWithoutLeakingItsMessage(): void
    {
        $this->open(1);
        $this->send(1, 'posts.breaks', null, ack: 4);

        $frame = array_last($this->sender->sent[1]);
        self::assertIsString($frame);
        self::assertStringNotContainsString('on fire', $frame);
        $failed = $this->lastFrame(1)['data'];
        self::assertIsArray($failed);
        self::assertIsArray($failed['errors']);
        self::assertSame(['S0000002'], array_column($failed['errors'], 'code'));
        self::assertSame(
            ['channel' => 'realtime', 'level' => 'error', 'message' => 'realtime.frame_failed', 'context' => ['event' => 'posts.breaks', 'exception' => 'RuntimeException', 'message' => 'the database is on fire']],
            $this->tracer->logs[0],
        );
    }

    #[Test]
    public function aResultThatCannotBeEncodedIsAnsweredAsFailed(): void
    {
        $this->open(1);
        $this->send(1, 'posts.unencodable', null, ack: 5);
        $failed = $this->lastFrame(1)['data'];
        self::assertIsArray($failed);
        self::assertIsArray($failed['errors']);

        self::assertSame(['S0000002'], array_column($failed['errors'], 'code'));
    }

    #[Test]
    public function aFireAndForgetEventIsNeverAnsweredEvenWhenAskedOrWhenItFails(): void
    {
        $this->open(1);
        $this->send(1, 'posts.typing', ['post' => 'p1'], ack: 11);
        $this->send(1, 'posts.breaks.quietly', null, ack: 12);

        self::assertCount(1, $this->frames(1), 'only ready');
        self::assertSame(['typing'], $this->posts->order);
        self::assertSame('realtime.frame_failed', $this->tracer->logs[0]['message'], 'the failure is still logged');
    }

    #[Test]
    public function pingIsAnsweredPongWithoutAnyHandler(): void
    {
        $this->open(1);
        $this->router->dispatchWsMessage(1, '{"event":"ping"}');

        self::assertSame(['event' => 'pong', 'data' => null], $this->lastFrame(1));
        self::assertSame([], $this->posts->messages);
    }

    #[Test]
    public function reservedNamesCannotBeRegisteredNorTheSameEventTwice(): void
    {
        foreach (['ping', 'ready', 'ack', 'posts.read'] as $name) {
            try {
                $this->route->on($name, [PostsSocket::class, 'read']);
                self::fail("'{$name}' was registered.");
            } catch (RoutingException $refused) {
                self::assertStringContainsString($name, $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aFrameThatIsNotAnEventIsIgnored(): void
    {
        $this->open(1);
        $this->router->dispatchWsMessage(1, 'not json');
        $this->router->dispatchWsMessage(1, '{"data":1}');

        self::assertCount(1, $this->frames(1));
    }

    #[Test]
    public function theThrottleDropsARepeatedFireAndForgetFrameAndLeavesAnsweredOnesAlone(): void
    {
        $this->container->set(Throttle::class, new Throttle(floor: 5.0));
        $this->route->middleware(Throttle::class);
        $this->open(1);

        $this->send(1, 'posts.typing', 'p1');
        $this->send(1, 'posts.typing', 'p1');
        $this->send(1, 'posts.read', 'p1', ack: 1);
        $this->send(1, 'posts.read', 'p1', ack: 2);

        self::assertSame(['typing', 'read', 'read'], $this->posts->order);
        self::assertSame([], $this->sender->disconnected);
    }

    #[Test]
    public function messageMiddlewareRunsAroundEveryMessageButNotAtOpenNorForPing(): void
    {
        $this->route->middleware(RecordingMessageMiddleware::class);

        $this->open(1);
        $this->router->dispatchWsMessage(1, '{"event":"ping"}');
        self::assertSame([], $this->middleware->order);

        $this->send(1, 'posts.read', 'p1', ack: 1);
        $this->send(1, 'posts.typing', null);

        self::assertSame(['before:posts.read', 'after:posts.read', 'before:posts.typing', 'after:posts.typing'], $this->middleware->order);
        self::assertSame(1, $this->door->asked, 'the door is asked once, at open');
    }

    #[Test]
    public function messageMiddlewareCanAnswerInTheHandlersPlace(): void
    {
        $this->route->middleware(RecordingMessageMiddleware::class);
        $this->middleware->answerInstead = ['throttled' => true];

        $this->open(1);
        $this->send(1, 'posts.read', 'p1', ack: 2);

        self::assertSame([], $this->posts->messages);
        self::assertSame(['ack' => 2, 'result' => ['throttled' => true]], $this->lastFrame(1)['data']);
    }

    #[Test]
    public function closeHandlersHearTheSocketWhileItIsStillInItsRooms(): void
    {
        $this->route->onClose([PostsSocket::class, 'left']);
        $this->open(1);
        $this->hub->socket(1)?->subscribe('posts:p1');

        $this->router->dispatchWsClose(1);

        self::assertCount(1, $this->posts->closed);
        self::assertSame('u7', $this->posts->closed[0]->identity->id);
        self::assertEqualsCanonicalizing(['u:u7', 'posts:p1'], $this->posts->closed[0]->rooms);
        self::assertNull($this->hub->socket(1));
        self::assertSame([], $this->hub->adapter()->roomsOf(1));
    }

    #[Test]
    public function aCloseHandlerThatThrowsIsLoggedAndNeverKeepsTheSocketStanding(): void
    {
        $this->route->onClose([PostsSocket::class, 'leftBadly'])->onClose([PostsSocket::class, 'left']);
        $this->open(1);

        $this->router->dispatchWsClose(1);

        self::assertSame(['leftBadly', 'left'], $this->posts->order, 'the next handler still hears it');
        self::assertSame('realtime.close_failed', $this->tracer->logs[0]['message']);
        self::assertNull($this->hub->socket(1));

        $this->send(1, 'posts.read', 'p1', ack: 1);
        self::assertSame(['leftBadly', 'left'], $this->posts->order, 'nothing is handled for a closed socket');
    }

    #[Test]
    public function aSocketRouteIsListedWithItsDoorsAndMiddleware(): void
    {
        $this->route->middleware(RecordingMessageMiddleware::class)->name('rt');

        $listed = array_values(array_filter($this->router->list(), static fn(array $route): bool => $route['methods'] === ['WS']));

        self::assertSame('/rt', $listed[0]['pattern']);
        self::assertSame('rt', $listed[0]['name']);
        self::assertSame([SignedInDoor::class, RecordingMessageMiddleware::class], $listed[0]['middlewares']);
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

    private function send(int $fd, string $event, mixed $data, int|null $ack = null): void
    {
        $this->router->dispatchWsMessage($fd, json_encode(['event' => $event, 'data' => $data] + ($ack === null ? [] : ['ack' => $ack]), JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function frames(int $fd): array
    {
        return array_map(
            static fn(string $frame): array => self::decode($frame),
            $this->sender->sent[$fd] ?? [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function lastFrame(int $fd): array
    {
        return array_last($this->frames($fd)) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $frame): array
    {
        $decoded = json_decode($frame, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $fields = [];

        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $fields[$key] = $value;
        }

        return $fields;
    }
}
