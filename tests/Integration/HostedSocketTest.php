<?php

declare(strict_types=1);

/**
 * A socket route on a host pattern opens on a host the pattern matches, with the page of that same host, and the
 * values its host matched reach its doors beside the path's.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Integration;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\RouterRT\Door\SameOrigin;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\RecordingDoor;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HostedSocketTest extends TestCase
{
    private RouterRT $router;

    private Hub $hub;

    private RecordingDoor $door;

    protected function setUp(): void
    {
        $container = new StubContainer();
        $sender = new FakeSender();
        $this->hub = new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender);
        $this->router = new RouterRT($container, new ResponseFactory(), $this->hub);
        $this->router->setBaseUrl('https://net5.example');
        $this->router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
        $container->set(SameOrigin::class, new SameOrigin($this->router));
        $this->door = new RecordingDoor();
        $container->set(RecordingDoor::class, $this->door);

        $this->router->ws('/rt', static function (): void {})->door(SameOrigin::class, RecordingDoor::class)->host('{workspace}.net5.example');
    }

    #[Test]
    public function theSamePathOnTheBaseHostIsASocketOfItsOwnWithItsOwnDoors(): void
    {
        $this->router->ws('/rt', static function (): void {})->door(SameOrigin::class)->host('net5.example');

        self::assertTrue($this->open(1, 'net5.example', 'https://net5.example'));
        self::assertSame([], $this->door->seen);
        self::assertTrue($this->open(2, 'acme.net5.example', 'https://acme.net5.example'));
        self::assertSame([['workspace' => 'acme']], $this->door->seen);
        self::assertFalse($this->open(3, 'net5.example', 'https://acme.net5.example'));
    }

    #[Test]
    public function itOpensOnItsOwnWorkspaceAndItsDoorsSeeTheWorkspace(): void
    {
        self::assertTrue($this->open(1, 'acme.net5.example', 'https://acme.net5.example'));
        self::assertSame([['workspace' => 'acme']], $this->door->seen);
    }

    #[Test]
    public function aPageOfAnotherWorkspaceCannotOpenIt(): void
    {
        self::assertFalse($this->open(1, 'acme.net5.example', 'https://other.net5.example'));
        self::assertSame([], $this->door->seen);
    }

    #[Test]
    public function aHostThePatternDoesNotMatchFindsNoSocket(): void
    {
        self::assertFalse($this->open(1, 'net5.example', 'https://net5.example'));
    }

    private function open(int $fd, string $host, string $origin): bool
    {
        $request = new ServerRequest('GET', '/rt', ['Host' => $host, 'Origin' => $origin]);
        $this->hub->handleOpen($fd, $request);

        return $this->router->dispatchWsOpen($fd, $request);
    }
}
