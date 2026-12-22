<?php

declare(strict_types=1);

/**
 * Admits a socket only when the page that opened it is the application's own: its Origin must
 * be the configured base URL's scheme, host and port. A socket route on a host pattern
 * (`{workspace}.example.com`) expects the base URL's scheme and port with the host its route
 * matched, built from the pattern and the matched values: the Host header is never copied,
 * the client writes it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Door;

use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;
use PHPdot\Routing\RouterRT\Router\RouterRT;

final readonly class SameOrigin implements DoorInterface
{
    public function __construct(
        private RouterRT $router,
    ) {}

    public function refusal(Socket $socket, array $params): string|null
    {
        $own = self::origin($this->router->getBaseUrl());

        if ($own === null) {
            return 'no_base_url';
        }

        $host = $this->router->matchedHost($socket);

        if ($host !== null) {
            $own = (string) preg_replace('#^([a-z]+://)[^:]+(:\d+)$#D', '${1}' . $host . '${2}', $own);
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
