<?php

declare(strict_types=1);

/**
 * The same-origin door compares the page's Origin with the configured base URL, and never
 * looks at the Host header.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Unit;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Door\SameOrigin;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RouterRT\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SameOriginTest extends TestCase
{
    #[Test]
    #[DataProvider('origins')]
    public function onlyThePagesOfTheConfiguredBaseUrlAreLetThrough(string $base, string $origin, string|null $refusal): void
    {
        self::assertSame($refusal, $this->door($base)->refusal($this->socket(['Origin' => $origin, 'Host' => 'app.example.com']), []));
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function origins(): array
    {
        return [
            'the same origin' => ['https://app.example.com', 'https://app.example.com', null],
            'case and the default port do not matter' => ['https://app.example.com', 'HTTPS://APP.example.com:443', null],
            'a base url written with its default port' => ['https://app.example.com:443', 'https://app.example.com', null],
            'a development origin with a port' => ['http://localhost:8080', 'http://localhost:8080', null],
            'another host' => ['https://app.example.com', 'https://evil.example', 'another_origin'],
            'a subdomain' => ['https://app.example.com', 'https://x.app.example.com', 'another_origin'],
            'the same host over http' => ['https://app.example.com', 'http://app.example.com', 'another_origin'],
            'another port' => ['https://app.example.com', 'https://app.example.com:8443', 'another_origin'],
            'no origin at all' => ['https://app.example.com', '', 'another_origin'],
            'null origin' => ['https://app.example.com', 'null', 'another_origin'],
        ];
    }

    #[Test]
    public function theHostHeaderIsNeverWhatDecides(): void
    {
        $forged = $this->socket(['Origin' => 'https://evil.example', 'Host' => 'evil.example']);

        self::assertSame('another_origin', $this->door('https://app.example.com')->refusal($forged, []));
    }

    #[Test]
    public function withNoBaseUrlConfiguredNobodyIsLetThrough(): void
    {
        $door = new SameOrigin($this->router());

        self::assertSame('no_base_url', $door->refusal($this->socket(['Origin' => 'https://app.example.com']), []));
    }

    #[Test]
    #[DataProvider('workspaces')]
    public function onAHostPatternThePageMustBeOnTheHostTheRouteMatched(string $host, string $origin, string|null $refusal): void
    {
        $router = $this->router();
        $router->setBaseUrl('https://example.com:8443');
        $router->host('{workspace}.example.com:8443');
        $router->ws('/rt', static function (): void {});

        self::assertSame($refusal, new SameOrigin($router)->refusal($this->socket(['Origin' => $origin, 'Host' => $host]), []));
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function workspaces(): array
    {
        return [
            'its own workspace' => ['acme.example.com:8443', 'https://acme.example.com:8443', null],
            'another workspace\'s page' => ['acme.example.com:8443', 'https://other.example.com:8443', 'another_origin'],
            'the bare site' => ['acme.example.com:8443', 'https://example.com:8443', 'another_origin'],
            'its own host over http' => ['acme.example.com:8443', 'http://acme.example.com:8443', 'another_origin'],
            'its own host on another port' => ['acme.example.com:8443', 'https://acme.example.com', 'another_origin'],
            'a host the pattern does not match' => ['evil.example:8443', 'https://evil.example:8443', 'another_origin'],
        ];
    }

    private function door(string $base): SameOrigin
    {
        $router = $this->router();
        $router->setBaseUrl($base);

        return new SameOrigin($router);
    }

    private function router(): RouterRT
    {
        $sender = new FakeSender();
        $router = new RouterRT(new StubContainer(), new ResponseFactory(), new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender));
        $router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);

        return $router;
    }

    /**
     * @param array<string, string> $headers
     */
    private function socket(array $headers): Socket
    {
        $sender = new FakeSender();

        return new Socket(1, new ServerRequest('GET', '/rt', $headers), new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender));
    }
}
