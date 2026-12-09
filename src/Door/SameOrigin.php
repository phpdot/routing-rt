<?php

declare(strict_types=1);

/**
 * Admits a socket only when the page that opened it is the application's own: its Origin must
 * be the configured base URL's scheme, host and port. The request's Host header is never
 * consulted — the client writes it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Door;

use PHPdot\Realtime\Socket;
use PHPdot\Routing\Router;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;

final readonly class SameOrigin implements DoorInterface
{
    public function __construct(
        private Router $router,
    ) {}

    public function refusal(Socket $socket, array $params): string|null
    {
        $own = self::origin($this->router->getBaseUrl());

        if ($own === null) {
            return 'no_base_url';
        }

        return self::origin($socket->request()->getHeaderLine('Origin')) === $own ? null : 'another_origin';
    }

    private static function origin(string $url): string|null
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => 0,
        };

        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }
}
