<?php

declare(strict_types=1);

/**
 * Every message of a socket, and its close handlers, run as whoever the socket belongs to.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Integration;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Security\ActorRunnerInterface;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Iam\Identities\ActorRunner;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Types\CliIdentity;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\CoroutineContexts;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\RecordingTracer;
use PHPdot\Routing\RouterRT\Tests\Stubs\SignedInDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPdot\Routing\RouterRT\Tests\Stubs\WhoIsRunning;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

#[RequiresPhpExtension('swoole')]
final class SocketActorTest extends TestCase
{
    private FakeSender $sender;

    private Hub $hub;

    private RouterRT $router;

    private IdentityContext $context;

    private WhoIsRunning $who;

    private RecordingTracer $tracer;

    protected function setUp(): void
    {
        $container = new StubContainer();
        $this->sender = new FakeSender();
        $this->hub = new Hub(new TableAdapter($this->sender, 64, 64, maxDepartures: 64), $this->sender);
        $this->router = new RouterRT($container, new ResponseFactory(), $this->hub);
        $this->router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $this->context = new IdentityContext(new CoroutineContexts());
        $this->context->setCurrent(new CliIdentity());
        $this->who = new WhoIsRunning($this->context);
        $this->tracer = new RecordingTracer();

        $container->set(WhoIsRunning::class, $this->who);
        $container->set(SignedInDoor::class, new SignedInDoor());
        $container->set(TracerInterface::class, $this->tracer);
        $container->set(ActorRunnerInterface::class, new ActorRunner($this->context));

        $events = static function (WsRoute $rt): void {
            $rt->on('who', [WhoIsRunning::class, 'ask']);
            $rt->onClose([WhoIsRunning::class, 'left']);
        };

        $this->router->ws('/rt', $events)->door(SignedInDoor::class);
        $this->router->ws('/public', $events);
    }

    #[Test]
    public function aMessageRunsAsTheSocketsUser(): void
    {
        $this->open(1, '/rt', 'user:42');
        $this->send(1, null, ack: 1);

        self::assertSame(['user:42' => ['user:42']], $this->who->seen);
        $answer = $this->lastFrame(1)['data'];
        self::assertIsArray($answer);
        self::assertSame('user:42', $answer['result']);
        self::assertSame('cli:cli', $this->context->identity()->type() . ':' . $this->context->identity()->id());
    }

    #[Test]
    public function aSocketNoDoorIdentifiedRunsAsTheGuest(): void
    {
        $this->open(1, '/public', null);
        $this->send(1, null, ack: 1);
        $this->router->dispatchWsClose(1);

        self::assertSame(['guest' => ['guest']], $this->who->seen);
        self::assertSame(['guest closed as guest'], $this->who->closed);
    }

    #[Test]
    public function closeHandlersRunAsTheSocketsUser(): void
    {
        $this->open(1, '/rt', 'user:42');
        $this->router->dispatchWsClose(1);

        self::assertSame(['user:42 closed as user:42'], $this->who->closed);
    }

    #[Test]
    public function twoSocketsOfTwoUsersInOneWorkerNeverSeeEachOthersIdentity(): void
    {
        $this->open(1, '/rt', 'user:1');
        $this->open(2, '/rt', 'user:2');

        Coroutine\run(function (): void {
            Coroutine::create(fn() => $this->send(1, 0.01, ack: 1));
            Coroutine::create(fn() => $this->send(2, 0.04, ack: 1));
        });

        self::assertSame(['user:1' => ['user:1', 'user:1'], 'user:2' => ['user:2', 'user:2']], $this->who->seen);
        $first = $this->lastFrame(1)['data'];
        $second = $this->lastFrame(2)['data'];
        self::assertIsArray($first);
        self::assertIsArray($second);
        self::assertSame('user:1', $first['result']);
        self::assertSame('user:2', $second['result']);
    }

    #[Test]
    public function aSocketWhoseIdentityNamesNobodyIsAnsweredAsFailedAndItsHandlerDoesNotRun(): void
    {
        $this->open(1, '/rt', 'alien:9');
        $this->send(1, null, ack: 1);

        self::assertSame([], $this->who->seen);
        $answer = $this->lastFrame(1)['data'];
        self::assertIsArray($answer);
        self::assertArrayHasKey('errors', $answer);
        self::assertSame('realtime.frame_failed', $this->tracer->logs[0]['message']);
    }

    private function open(int $fd, string $path, string|null $user): void
    {
        $request = new ServerRequest('GET', $path, ['Host' => 'example.com'])->withCookieParams($user === null ? [] : ['user' => $user]);
        $this->hub->handleOpen($fd, $request);

        self::assertTrue($this->router->dispatchWsOpen($fd, $request));
    }

    private function send(int $fd, float|null $pause, int $ack): void
    {
        $this->router->dispatchWsMessage($fd, json_encode(['event' => 'who', 'data' => $pause, 'ack' => $ack], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function lastFrame(int $fd): array
    {
        return self::decode(array_last($this->sender->sent[$fd] ?? []) ?? '{}');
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
