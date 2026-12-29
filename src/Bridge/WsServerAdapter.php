<?php

declare(strict_types=1);

/**
 * Serves RouterRT on a real phpdot Server — the server-side WebSocket
 * contract translated onto the router's dispatch.
 *
 * RouterRT deliberately does not implement WebSocketHandlerInterface itself:
 * the server's callbacks carry the transport's send/close closures, which are
 * not the router's to own. This adapter is the composition instead — pass it
 * to Server::serve() and the WebSocket half of the router comes alive:
 *
 *     $registry = new ConnectionRegistry($server);
 *     $hub      = new Hub(new TableAdapter($registry), $registry);
 *     $router   = new RouterRT($container, $responseFactory, $hub);
 *     $router->ws('/rt', fn (WsRoute $rt) => $rt->on('posts.read', [PostsSocket::class, 'read']));
 *     $server->serve(new WsServerAdapter(http: $pipeline, router: $router, hub: $hub));
 *
 * The Hub's outbound frames travel the registry — the canonical seam the
 * server package ships for exactly this — so this class carries no bridge of
 * its own, only the lifecycle translation:
 *
 *   - OPEN calls Hub::handleOpen() BEFORE dispatchWsOpen(): the dispatch
 *     refuses an fd the Hub has no Socket for, so the Socket is created
 *     first (the asymmetric handshake — close mirrors it by letting
 *     dispatchWsClose clean the Hub up itself). A refused socket is closed
 *     with the code the router gives — 4401 when nobody is signed in, 4403
 *     when a door says no; both final, the page must not reconnect; 1011
 *     when a door failed, and the page tries again — and dropped from the Hub.
 *   - MESSAGE calls Hub::touch(): RouterRT never refreshes the Hub's
 *     liveness clock, and without this a continuously chatty client is
 *     reaped as idle.
 *
 * HTTP requests go to the application's own handler — the middleware pipeline
 * that ends in the router — never straight to the router: a request that
 * skipped the pipeline would skip its security headers, error handling,
 * session and CSRF checks.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Bridge;

use Closure;
use PHPdot\Contracts\Server\WebSocketHandlerInterface;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class WsServerAdapter implements WebSocketHandlerInterface, RequestHandlerInterface
{
    /**
     * @param RequestHandlerInterface $http The application's HTTP handler: its whole pipeline, ending in the router
     * @param RouterRT $router Routes WebSocket opens, frames and closes
     * @param Hub $hub Owns the sockets
     */
    public function __construct(
        private RequestHandlerInterface $http,
        private RouterRT $router,
        private Hub $hub,
    ) {}

    /**
     * @inheritDoc
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->http->handle($request);
    }

    /**
     * @inheritDoc
     */
    public function handleWsOpen(
        int $fd,
        ServerRequestInterface $request,
        Closure $send,
        Closure $sendBinary,
        Closure $close,
    ): bool {
        $this->hub->handleOpen($fd, $request);
        $admitted = false;

        try {
            return $admitted = $this->router->dispatchWsOpen($fd, $request);
        } finally {
            if (!$admitted) {
                $code = $this->router->refusedWith($fd);
                $close($code, match ($code) {
                    RouterRT::SIGNED_OUT => 'signed out',
                    RouterRT::FAILED => 'failed',
                    default => 'refused',
                });
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function handleWsMessage(int $fd, string $data, int $opcode): void
    {
        $this->hub->touch($fd);

        $this->router->dispatchWsMessage($fd, $data);
    }

    /**
     * @inheritDoc
     */
    public function handleWsClose(int $fd, int $code, string $reason): void
    {
        $this->router->dispatchWsClose($fd);
    }
}
