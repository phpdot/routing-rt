<?php

declare(strict_types=1);

/**
 * The adapter hands HTTP to the application's handler — its whole pipeline — and never straight
 * to the router.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Unit;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\RouterRT\Bridge\WsServerAdapter;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class WsServerAdapterTest extends TestCase
{
    #[Test]
    public function anHttpRequestGoesThroughTheApplicationsHandlerNotStraightToTheRouter(): void
    {
        $sender = new FakeSender();
        $hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender);
        $router = new RouterRT(new StubContainer(), new ResponseFactory(), $hub);
        $router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $router->get('/page', static fn(): ResponseInterface => new ResponseFactory()->createResponse(200));

        $pipeline = new class ($router) implements RequestHandlerInterface {
            public int $seen = 0;

            public function __construct(private readonly RouterRT $router) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen++;

                return $this->router->handle($request)->withHeader('X-Content-Type-Options', 'nosniff');
            }
        };

        $response = new WsServerAdapter(http: $pipeline, router: $router, hub: $hub)
            ->handle(new ServerRequest('GET', '/page', ['Host' => 'localhost']));

        self::assertSame(1, $pipeline->seen);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'), 'what the pipeline adds is on the response');
    }
}
