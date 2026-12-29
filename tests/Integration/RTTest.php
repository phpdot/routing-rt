<?php

declare(strict_types=1);

namespace PHPdot\Routing\RouterRT\Tests\Integration;

use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\Matcher\RouteMatch;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\FeedControllerStub;
use PHPdot\Routing\RouterRT\Tests\Stubs\NotAControllerStub;
use PHPdot\Routing\RouterRT\Tests\Stubs\RejectingMiddleware;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubMiddleware;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * RouterRT — HTTP and SSE routing beside the socket routes; the socket routes
 * themselves are covered by SocketRouteTest.
 */
final class RTTest extends TestCase
{
    private RouterRT $rt;

    private StubContainer $container;

    private Hub $hub;

    private FakeSender $sender;

    protected function setUp(): void
    {
        $this->container = new StubContainer();
        $this->sender = new FakeSender();
        $this->hub = new Hub(new TableAdapter($this->sender, 64, 64, maxDepartures: 64), $this->sender);
        $this->rt = new RouterRT($this->container, new ResponseFactory(), $this->hub);
        $this->rt->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
    }

    // --- SSE ---

    #[Test]
    public function handleSseReturnsTrueOnMatch(): void
    {
        $this->rt->sse('/feed', FeedControllerStub::class);
        $output = '';

        $handled = $this->rt->handleSse(
            $this->sseRequest('/feed'),
            function (string $data) use (&$output): bool {
                $output .= $data;

                return true;
            },
            static fn(): null => null,
        );

        self::assertTrue($handled);
        self::assertStringContainsString('event: ping', $output);
    }

    #[Test]
    public function aStreamOnASealedIdOpensOnlyForAnIdThatOpens(): void
    {
        $crypto = new Crypto(new CryptoConfig(key: 'a-test-key-a-test-key-a-test-key-a-test-key'));
        $this->container->set(CipherInterface::class, $crypto);
        $this->rt->sse('/feed/{id:uuid|sealed}', FeedControllerStub::class)->seals('feeds.feed');
        $write = static fn(string $data): bool => true;
        $close = static fn(): null => null;

        self::assertTrue($this->rt->handleSse($this->sseRequest('/feed/' . $crypto->encrypt('01a23ebe-4718-7c62-9bf1-0a67ff06236b', 'feeds.feed')), $write, $close));
        self::assertFalse($this->rt->handleSse($this->sseRequest('/feed/01a23ebe-4718-7c62-9bf1-0a67ff06236b'), $write, $close));
        self::assertFalse($this->rt->handleSse($this->sseRequest('/feed/' . $crypto->encrypt('01a23ebe-4718-7c62-9bf1-0a67ff06236b', 'notes.note')), $write, $close));
    }

    #[Test]
    public function handleSseReturnsFalseOnNoMatch(): void
    {
        $this->rt->sse('/feed', FeedControllerStub::class);

        $handled = $this->rt->handleSse(
            $this->sseRequest('/unknown'),
            static fn(string $d): bool => true,
            static fn(): null => null,
        );

        self::assertFalse($handled);
    }

    #[Test]
    public function handleSseReturnsFalseWithoutAcceptHeader(): void
    {
        $this->rt->sse('/feed', FeedControllerStub::class);

        $handled = $this->rt->handleSse(
            $this->request('/feed'),
            static fn(string $d): bool => true,
            static fn(): null => null,
        );

        self::assertFalse($handled);
    }

    #[Test]
    public function handleSseThrowsForInvalidController(): void
    {
        $this->rt->sse('/feed', NotAControllerStub::class);

        $this->expectException(RuntimeException::class);

        $this->rt->handleSse(
            $this->sseRequest('/feed'),
            static fn(string $d): bool => true,
            static fn(): null => null,
        );
    }

    #[Test]
    public function sseRouteMiddlewareRunsAroundTheStream(): void
    {
        StubMiddleware::$calls = 0;
        $this->container->set(StubMiddleware::class, new StubMiddleware());
        $this->rt->sse('/feed', FeedControllerStub::class)->middleware(StubMiddleware::class);
        $output = '';

        $handled = $this->rt->handleSse(
            $this->sseRequest('/feed'),
            function (string $data) use (&$output): bool {
                $output .= $data;

                return true;
            },
            static fn(): null => null,
        );

        self::assertTrue($handled, 'a proceeding middleware lets the stream run');
        self::assertSame(1, StubMiddleware::$calls, 'the route middleware executed exactly once');
        self::assertStringContainsString('event: ping', $output);
    }

    #[Test]
    public function aRefusingSseMiddlewareStopsTheStreamBeforeItStarts(): void
    {
        RejectingMiddleware::$refuses = true;
        $this->container->set(RejectingMiddleware::class, new RejectingMiddleware());
        $this->rt->sse('/private', FeedControllerStub::class)->middleware(RejectingMiddleware::class);
        $output = '';

        $handled = $this->rt->handleSse(
            $this->sseRequest('/private'),
            function (string $data) use (&$output): bool {
                $output .= $data;

                return true;
            },
            static fn(): null => null,
        );

        self::assertFalse($handled, 'a refusing middleware answers false, for the pipeline fallthrough');
        self::assertSame('', $output, 'no stream byte was written');
    }

    // --- HTTP + RT coexistence ---

    #[Test]
    public function httpWsAndSseRoutesCompileAndList(): void
    {
        $this->rt->get('/users', ['UserController', 'index']);
        $this->rt->ws('/rt', static function (): void {});
        $this->rt->sse('/time', FeedControllerStub::class);
        $this->rt->compile();

        self::assertInstanceOf(RouteMatch::class, $this->rt->match('GET', ['users']));

        $methods = array_map(static fn(array $r): mixed => $r['methods'], $this->rt->list());
        self::assertContains(['GET'], $methods);
        self::assertContains(['WS'], $methods);
        self::assertContains(['SSE'], $methods);
    }

    #[Test]
    public function sseRouteSupportsWhereConstraint(): void
    {
        $route = $this->rt->sse('/events/{type}', FeedControllerStub::class);
        $route->where('type', '[a-z]+');

        self::assertSame(['type' => '[a-z]+'], $route->getWhere());
    }

    // --- helpers ---

    private function request(string $path): ServerRequestInterface
    {
        return new ServerRequest('GET', $path, ['Host' => 'localhost']);
    }

    private function sseRequest(string $path): ServerRequestInterface
    {
        return (new ServerRequest('GET', $path, ['Host' => 'localhost']))
            ->withHeader('Accept', 'text/event-stream');
    }
}
