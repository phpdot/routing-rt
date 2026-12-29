<?php

declare(strict_types=1);

/**
 * RouterRT — the HTTP Router with real-time routes beside it, matched by the same trie: named
 * parameters, where(), names.
 *
 * A socket route (`ws('/rt', ...)`) is the path a page opens its one socket on. Doors decide,
 * once, who may open it; the events the socket answers are registered like HTTP routes and each
 * goes to its own method, whose return value is the answer; message middleware runs around
 * every message. Rooms, presence and broadcasting are the Hub's, beneath.
 *
 * An SSE route (`sse('/feed', ...)`) takes the app's own PSR-15 middlewares, run around the
 * stream — a refusing middleware stops the stream before it starts and the request falls
 * through to the normal HTTP pipeline.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Router;

use Closure;
use JsonException;
use Override;
use PHPdot\Contracts\Logs\TraceKernelInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Realtime\SocketIdentity;
use PHPdot\Contracts\Security\ActorRunnerInterface;
use PHPdot\Contracts\Server\SseHandlerInterface;
use PHPdot\Contracts\Server\WorkerNumbersInterface;
use PHPdot\Error\ErrorBag;
use PHPdot\Error\ErrorBagFactory;
use PHPdot\Error\ErrorCodeInterface;
use PHPdot\Realtime\Hub;
use PHPdot\Realtime\Socket;
use PHPdot\Routing\Compiler\RouteCompiler;
use PHPdot\Routing\Contract\MatcherInterface;
use PHPdot\Routing\Contract\RouteProviderInterface;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Matcher\HostPattern;
use PHPdot\Routing\Matcher\RouteMatch;
use PHPdot\Routing\Matcher\TrieMatcher;
use PHPdot\Routing\Route\Route;
use PHPdot\Routing\Route\RouteCollection;
use PHPdot\Routing\Router;
use PHPdot\Routing\RouterRT\Channel\SocketClosed;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;
use PHPdot\Routing\RouterRT\Channel\WsEvent;
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;
use PHPdot\Routing\RouterRT\Contract\MessageMiddlewareInterface;
use PHPdot\Routing\RouterRT\Contract\SocketRouteProviderInterface;
use PHPdot\Routing\RouterRT\Contract\SSEController;
use PHPdot\Routing\RouterRT\Transport\SSEWriter;
use PHPdot\Routing\Utils\Path;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

final class RouterRT extends Router implements SseHandlerInterface
{
    /**
     * The close code of a refused socket. It is final: the page must not reconnect.
     */
    public const int REFUSED = 4403;

    /**
     * The close code of a socket whose door found nobody signed in: a door that throws an exception answering 401
     * from getStatusCode(), as an HTTP error page would. It is final too; the page asks its reader to sign in again.
     */
    public const int SIGNED_OUT = 4401;

    /**
     * The close code of a socket whose door failed and so never answered: nobody was refused, and the page tries again.
     */
    public const int FAILED = 1011;

    /**
     * The actor of a socket no door identified.
     */
    public const string GUEST = 'guest';

    private const string NO_CODES = 'Socket routes need the application\'s error codes: call wsErrors() before ws().';

    private RouteCollection $rtRoutes;

    private OpenGate $gate;

    private ErrorCodeInterface|null $eventUnknown = null;

    private ErrorCodeInterface|null $failed = null;
    private MatcherInterface|null $rtMatcher = null;

    /**
     * The socket route → its doors, events and middleware, by the route's object id: one path may be a socket route
     * on several hosts, each with doors of its own.
     *
     * @var array<int, WsRoute>
     */
    private array $wsRoutes = [];

    /**
     * fd → the socket route an admitted connection belongs to. Per-worker: a WS fd is
     * owned by the worker that accepted it, and all of its open/message/close
     * events dispatch to that same worker (same locality as Hub::$sockets).
     *
     * @var array<int, array{socket: Socket, route: WsRoute, params: array<string, int|string>, traceparent: string|null}>
     */
    private array $wsBindings = [];

    /**
     * The close code of each socket refused since its open was decided, until the transport asks for it.
     *
     * @var array<int, int>
     */
    private array $refusals = [];

    /**
     * __construct.
     *
     * @param ContainerInterface $container
     * @param ResponseFactoryInterface $responseFactory
     * @param Hub $hub
     * @param OpenGate $gate Holds a frame or close until its socket's open is decided
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly Hub $hub,
        OpenGate $gate = new OpenGate(),
    ) {
        parent::__construct($container, $responseFactory);
        $this->rtRoutes = new RouteCollection();
        $this->gate = $gate;
    }

    /**
     * Adds what one provider registers: its HTTP routes, then its socket routes when it has any.
     */
    #[Override]
    public function provide(RouteProviderInterface $provider): void
    {
        parent::provide($provider);

        if ($provider instanceof SocketRouteProviderInterface) {
            $provider->sockets($this);
        }
    }

    /**
     * Gives the router the application's error codes: a package defines none of its own.
     *
     * @param ErrorCodeInterface $eventUnknown Answered when nothing is registered for the event a page sent
     * @param ErrorCodeInterface $failed Answered when a handler threw, or its result could not be sent
     */
    public function wsErrors(ErrorCodeInterface $eventUnknown, ErrorCodeInterface $failed): void
    {
        $this->eventUnknown = $eventUnknown;
        $this->failed = $failed;
    }

    /**
     * Registers a socket route: the path pages open their socket on. The closure registers the
     * events the socket answers; doors and message middleware are added on what is returned.
     *
     *     $router->ws('/rt', function (WsRoute $rt): void {
     *         $rt->on('posts.read', [PostsSocket::class, 'read']);
     *     })->door(SameOrigin::class, SignedIn::class);
     *
     * @param string $pattern The path, with route parameters like any other route
     * @param Closure(WsRoute): void $events Registers the route's events
     *
     * @return WsRoute
     */
    public function ws(string $pattern, Closure $events): WsRoute
    {
        if ($this->eventUnknown === null || $this->failed === null) {
            throw new RoutingException(self::NO_CODES);
        }

        $route = $this->addRtRoute('WS', $pattern, $events);
        $wsRoute = new WsRoute($route);
        $events($wsRoute);
        $this->wsRoutes[spl_object_id($route)] = $wsRoute;

        return $wsRoute;
    }

    /**
     * Decides whether a socket may open: its path must be a socket route and every door of that
     * route must let it through. An admitted socket is told `ready`. A refused one is logged with
     * the reason and dropped from the hub — whatever rooms or identity an earlier door gave it go
     * with it — and must be closed by the caller with the code {@see self::refusedWith()} gives. A
     * door that throws, or that cannot be built, lets nobody in and answers FAILED; one that throws an exception
     * answering 401 refuses as SIGNED_OUT.
     *
     * Call Hub::handleOpen($fd, $request) first — the socket must exist.
     *
     * @param int $fd
     * @param ServerRequestInterface $request The upgrade request
     *
     * @return bool Whether the socket was admitted
     */
    public function dispatchWsOpen(int $fd, ServerRequestInterface $request): bool
    {
        unset($this->refusals[$fd]);
        $open = $this->gate->opening($fd);
        $socket = $this->hub->socket($fd);
        $admitted = false;

        try {
            $traceparent = $request->getHeaderLine('traceparent');

            return $admitted = $this->traced('socket open', $traceparent === '' ? null : $traceparent, fn(): bool => $this->open($fd, $request));
        } catch (Throwable $failure) {
            $this->refusals[$fd] = self::FAILED;

            throw $failure;
        } finally {
            try {
                if (!$admitted && $socket !== null && $this->hub->socket($fd) === $socket) {
                    $this->hub->handleClose($fd);
                }
            } finally {
                $this->gate->decided($fd, $open);
            }
        }
    }

    /**
     * The close code for a socket dispatchWsOpen() did not admit: SIGNED_OUT when a door found nobody signed in, FAILED
     * when one failed, REFUSED otherwise. Asked once, by whoever closes the socket.
     *
     * @param int $fd
     *
     * @return int
     */
    public function refusedWith(int $fd): int
    {
        $code = $this->refusals[$fd] ?? self::REFUSED;
        unset($this->refusals[$fd]);

        return $code;
    }

    private function open(int $fd, ServerRequestInterface $request): bool
    {
        $socket = $this->hub->socket($fd);

        if ($socket === null) {
            return false;
        }

        $match = $this->matchChannel($request);
        $route = $match === null ? null : ($this->wsRoutes[spl_object_id($match->getRoute())] ?? null);

        if ($match === null || $route === null) {
            return $this->refuse($request, 'not_the_socket_path');
        }

        $params = $this->normaliseParams($match->getParameters());

        foreach ($route->getDoors() as $doorClass) {
            /**
             * Building a door may wait for what it asks with, a database connection, and wait in vain: that is a door
             * that failed as much as one that throws when asked.
             */
            try {
                $door = $this->container->get($doorClass);
                $reason = $door instanceof DoorInterface ? $door->refusal($socket, $params) : null;
            } catch (Throwable $failure) {
                if (self::signedOut($failure)) {
                    $this->refusals[$fd] = self::SIGNED_OUT;

                    return $this->refuse($request, 'not_signed_in');
                }

                $this->tracer()?->channel('realtime')->error('realtime.door_failed', [
                    'door' => $doorClass,
                    'exception' => $failure::class,
                    'message' => $failure->getMessage(),
                ]);

                $this->refusals[$fd] = self::FAILED;
                $door = null;
                $reason = 'door_failed';
            }

            if ($door !== null && !$door instanceof DoorInterface) {
                throw new RoutingException("'{$doorClass}' must implement " . DoorInterface::class);
            }

            if ($reason !== null) {
                return $this->refuse($request, $reason);
            }
        }

        if ($this->hub->socket($fd) !== $socket) {
            return false;
        }

        $this->wsBindings[$fd] = ['socket' => $socket, 'route' => $route, 'params' => $params, 'traceparent' => $this->traceparent()];
        $socket->emit('ready');

        return true;
    }

    private function refuse(ServerRequestInterface $request, string $reason): bool
    {
        $this->tracer()?->channel('security')->notice('realtime.refused', [
            'reason' => $reason,
            'origin' => $request->getHeaderLine('Origin'),
            'path' => $request->getUri()->getPath(),
        ]);

        return false;
    }

    /**
     * Handles one frame a page sent: `ping` is answered `pong`; anything else goes to the method
     * registered for its event on the socket's route, through the route's message middleware.
     *
     * When the frame carries an `ack` id the page is always answered, in an `ack` frame:
     * `{ack, result}` with what the handler returned, `{ack, errors}` when it returned an
     * ErrorBag, when nothing is registered for the event, or when the handler threw. An event
     * marked noAck() is never answered.
     *
     * @param int $fd
     * @param string $data The frame as it came on the line, in the line's encoding
     *
     * @return void
     */
    public function dispatchWsMessage(int $fd, string $data): void
    {
        $this->gate->await($fd);

        $socket = $this->hub->socket($fd);
        $binding = $this->wsBindings[$fd] ?? null;

        if ($socket === null || $binding === null || $binding['socket'] !== $socket) {
            return;
        }

        $decoded = $this->hub->receive($data);

        if ($decoded === null) {
            return;
        }

        if ($decoded['event'] === 'ping') {
            $socket->emit('pong');

            return;
        }

        if ($decoded['event'] === WsRoute::AS_OF) {
            $this->counted(
                'socket ' . WsRoute::AS_OF,
                $binding['traceparent'],
                fn(): bool => $this->asOf($socket, $binding['route'], $binding['params'], $decoded['data'], $decoded['ack']),
            );

            return;
        }

        $event = $binding['route']->event($decoded['event']);

        $this->counted(
            'socket ' . ($event === null ? 'unknown event' : $event->name),
            $binding['traceparent'],
            fn(): bool => $this->message($socket, $binding['route'], $binding['params'], $event, $decoded['data'], $decoded['ack']),
        );
    }

    /**
     * One message as its own unit of work, counted among the worker's numbers when the application gathers any.
     *
     * @param callable(): bool $work Whether it was answered; false when the server failed it
     */
    private function counted(string $name, string|null $traceparent, callable $work): void
    {
        $began = hrtime(true);
        $answered = false;

        try {
            $answered = $this->traced($name, $traceparent, $work);
        } finally {
            $numbers = $this->container->has(WorkerNumbersInterface::class) ? $this->container->get(WorkerNumbersInterface::class) : null;

            if ($numbers instanceof WorkerNumbersInterface) {
                $numbers->handled('message', $name, (hrtime(true) - $began) / 1e9, !$answered);
            }
        }
    }

    /**
     * Answers the as-of question: each collection the route has a method for, and the page asked about, gets its
     * part of the question; the answer holds each one's records, by collection. A collection nobody answers for is
     * left out; one method's ErrorBag answers the whole question. It is one message, so the route's middleware runs
     * once for all of it, as for any other: what a door looks up of the asker is looked up once.
     *
     * @param array<string, int|string> $params
     *
     * @return bool Whether it was answered; false when a method failed
     */
    private function asOf(Socket $socket, WsRoute $route, array $params, mixed $data, int|null $ack): bool
    {
        if (!is_array($data) || $route->getAsOf() === []) {
            $this->answer($socket, $ack, ['errors' => $this->errors($this->eventUnknown)]);

            return true;
        }

        try {
            $identity = $socket->identity() ?? new SocketIdentity(self::GUEST);
            $message = new SocketMessage(event: WsRoute::AS_OF, data: $data, socket: $socket, params: $params, identity: $identity, answers: true);
            $result = array_intersect_key($route->getAsOf(), $data) === [] ? [] : $this->acting($identity, fn(): mixed => $this->through($route, $message, fn(SocketMessage $message): mixed => $this->records($route, $message)));

            $this->answer($socket, $ack, $result instanceof ErrorBag ? ['errors' => $result->toArray()] : ['result' => $result]);

            return true;
        } catch (Throwable $failure) {
            $this->failed($failure);
            $this->tracer()?->channel('realtime')->error('realtime.frame_failed', [
                'event' => WsRoute::AS_OF,
                'exception' => $failure::class,
                'message' => $failure->getMessage(),
            ]);

            $this->answer($socket, $ack, ['errors' => $this->errors($this->failed)]);

            return false;
        }
    }

    /**
     * @param array<string, int|string> $params
     */
    private function message(Socket $socket, WsRoute $route, array $params, WsEvent|null $event, mixed $data, int|null $ack): bool
    {
        if ($event === null) {
            $this->answer($socket, $ack, ['errors' => $this->errors($this->eventUnknown)]);

            return true;
        }

        $answers = $event->answers() ? $ack : null;

        try {
            $message = new SocketMessage(
                event: $event->name,
                data: $data,
                socket: $socket,
                params: $params,
                identity: $socket->identity() ?? new SocketIdentity(self::GUEST),
                answers: $event->answers(),
            );
            $result = $this->acting($message->identity, fn(): mixed => $this->through($route, $message, fn(SocketMessage $message): mixed => $this->call($event->class, $event->method, $message)));

            $this->answer($socket, $answers, $result instanceof ErrorBag ? ['errors' => $result->toArray()] : ['result' => $result]);

            return true;
        } catch (Throwable $failure) {
            $this->failed($failure);
            $this->tracer()?->channel('realtime')->error('realtime.frame_failed', [
                'event' => $event->name,
                'exception' => $failure::class,
                'message' => $failure->getMessage(),
            ]);

            $this->answer($socket, $answers, ['errors' => $this->errors($this->failed)]);

            return false;
        }
    }

    /**
     * Ends a socket: the route's close handlers hear it first, while the socket is still in its
     * rooms; one that throws is logged and never keeps the socket standing. Then the hub drops it.
     *
     * @param int $fd
     *
     * @return void
     */
    public function dispatchWsClose(int $fd): void
    {
        $this->gate->await($fd);

        $binding = $this->wsBindings[$fd] ?? null;
        $socket = $this->hub->socket($fd);

        if ($binding !== null && $socket !== null && $binding['socket'] === $socket && $binding['route']->getCloseHandlers() !== []) {
            $this->traced('socket close', $binding['traceparent'], fn() => $this->closed($fd, $socket, $binding['route'], $binding['params']));
        }

        unset($this->wsBindings[$fd]);
        $this->hub->handleClose($fd);
    }

    /**
     * @param array<string, int|string> $params
     */
    private function closed(int $fd, Socket $socket, WsRoute $route, array $params): void
    {
        $closed = new SocketClosed(
            socket: $socket,
            params: $params,
            identity: $socket->identity() ?? new SocketIdentity(self::GUEST),
            rooms: $this->hub->adapter()->roomsOf($fd),
        );

        foreach ($route->getCloseHandlers() as [$class, $method]) {
            try {
                $this->acting($closed->identity, fn(): mixed => $this->call($class, $method, $closed));
            } catch (Throwable $failure) {
                $this->failed($failure);
                $this->tracer()?->channel('realtime')->error('realtime.close_failed', [
                    'handler' => $class . '::' . $method,
                    'exception' => $failure::class,
                    'message' => $failure->getMessage(),
                ]);
            }
        }
    }

    /**
     * Runs the work as its own unit of work in the given trace, when the application traces.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function traced(string $name, string|null $traceparent, callable $work): mixed
    {
        $traces = $this->container->has(TraceKernelInterface::class) ? $this->container->get(TraceKernelInterface::class) : null;

        return $traces instanceof TraceKernelInterface ? $traces->handle($name, $work, $traceparent) : $work();
    }

    /**
     * The trace the current unit of work belongs to, for the socket's later messages to continue.
     */
    private function traceparent(): string|null
    {
        return $this->container->has(TraceKernelInterface::class) ? $this->tracer()?->context()->toTraceparent() : null;
    }

    /**
     * Runs the work as whoever the socket belongs to, when the application binds a runner.
     *
     * @param callable(): mixed $work
     */
    private function acting(SocketIdentity $identity, callable $work): mixed
    {
        $actors = $this->container->has(ActorRunnerInterface::class) ? $this->container->get(ActorRunnerInterface::class) : null;

        return $actors instanceof ActorRunnerInterface ? $actors->runAs($identity->id, $work) : $work();
    }

    /**
     * Whether a door's failure says nobody is signed in: an exception that answers 401, as an HTTP error would.
     */
    private static function signedOut(Throwable $failure): bool
    {
        return method_exists($failure, 'getStatusCode') && $failure->getStatusCode() === 401;
    }

    private function failed(Throwable $failure): void
    {
        if ($this->container->has(TraceKernelInterface::class)) {
            $this->tracer()?->current()->setStatus('error', $failure->getMessage());
        }
    }

    /**
     * Each collection's records from its own method, which is given its part of the question alone; the first ErrorBag
     * ends it. The question is the one the middleware let through: what it took out or changed stays so.
     *
     * @return array<string, mixed>|ErrorBag
     */
    private function records(WsRoute $route, SocketMessage $message): array|ErrorBag
    {
        $data = is_array($message->data) ? $message->data : [];
        $records = [];

        foreach (array_intersect_key($route->getAsOf(), $data) as $collection => $event) {
            $result = $this->call($event->class, $event->method, new SocketMessage(event: $event->name, data: $data[$collection], socket: $message->socket, params: $message->params, identity: $message->identity, answers: true));

            if ($result instanceof ErrorBag) {
                return $result;
            }

            $records[$collection] = $result;
        }

        return $records;
    }

    /**
     * The route's message middleware in their order, then the work.
     *
     * @param Closure(SocketMessage): mixed $work
     */
    private function through(WsRoute $route, SocketMessage $message, Closure $work): mixed
    {
        $chain = $work;

        foreach (array_reverse($route->getMiddlewares()) as $middlewareClass) {
            $middleware = $this->container->get($middlewareClass);

            if (!$middleware instanceof MessageMiddlewareInterface) {
                throw new RoutingException("'{$middlewareClass}' must implement " . MessageMiddlewareInterface::class);
            }

            $next = $chain;
            $chain = static fn(SocketMessage $message): mixed => $middleware->process($message, $next);
        }

        return $chain($message);
    }

    /**
     * @param class-string $class
     */
    private function call(string $class, string $method, SocketMessage|SocketClosed $subject): mixed
    {
        $handler = [$this->container->get($class), $method];

        if (!is_callable($handler)) {
            throw new RoutingException("Socket handler {$class}::{$method} cannot be called.");
        }

        return $handler($subject);
    }

    /**
     * @param array<string, mixed> $reply
     */
    private function answer(Socket $socket, int|null $ack, array $reply): void
    {
        if ($ack === null) {
            return;
        }

        try {
            $socket->emit('ack', ['ack' => $ack, ...$reply]);
        } catch (JsonException $failure) {
            $this->tracer()?->channel('realtime')->error('realtime.frame_failed', [
                'exception' => $failure::class,
                'message' => $failure->getMessage(),
            ]);

            $socket->emit('ack', ['ack' => $ack, 'errors' => $this->errors($this->failed)]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function errors(ErrorCodeInterface|null $error): array
    {
        if ($error === null) {
            throw new RoutingException(self::NO_CODES);
        }

        $factory = $this->container->has(ErrorBagFactory::class) ? $this->container->get(ErrorBagFactory::class) : null;
        $bag = $factory instanceof ErrorBagFactory ? $factory->create() : new ErrorBag();

        return $bag->add($error)->toArray();
    }

    private function tracer(): TracerInterface|null
    {
        $tracer = $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface ? $tracer : null;
    }

    /**
     * The host a socket's route matched, built from the route's host pattern and the values it matched, never read
     * from the Host header: null when the socket's route names no host pattern.
     *
     * @param Socket $socket The socket being opened
     *
     * @return string|null The host, without a port
     */
    public function matchedHost(Socket $socket): string|null
    {
        $match = $this->matchChannel($socket->request());

        if ($match === null) {
            return null;
        }

        $route = $match->getRoute();
        $values = array_intersect_key($match->getParameters(), array_flip($match->getHostParameters()));
        $header = $socket->request()->getHeaderLine('host');

        foreach ($route->getHosts() as $host) {
            if (!HostPattern::isPattern($host)) {
                continue;
            }

            $pattern = HostPattern::of($host, $this->getPatterns(), $route->getWhere());

            if ($pattern->match($header) === null) {
                continue;
            }

            $filled = $pattern->fill(array_filter($values, static fn(mixed $value): bool => is_string($value) || is_int($value)), $route->getName() ?? $route->getPattern());

            return (string) preg_replace('/:\d{1,5}$/D', '', $filled);
        }

        return null;
    }

    /**
     * Match a socket's path and host against the socket routes.
     *
     * @param ServerRequestInterface $request The socket's opening request
     *
     * @return RouteMatch|null
     */
    private function matchChannel(ServerRequestInterface $request): RouteMatch|null
    {
        if ($this->rtMatcher === null) {
            $this->compileRtRoutes();
        }

        assert($this->rtMatcher instanceof MatcherInterface);

        $result = $this->rtMatcher->match('WS', Path::segments($request->getUri()->getPath()), $request->getHeaderLine('host'));

        return $result instanceof RouteMatch ? $result : null;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, int|string>
     */
    private function normaliseParams(array $params): array
    {
        return array_map(
            static fn(mixed $value): int|string => match (true) {
                is_int($value) => $value,
                is_string($value) => $value,
                default => '',
            },
            $params,
        );
    }

    /**
     * Register an SSE route.
     *
     * @param string $handler Class name implementing SSEController
     * @param string $pattern
     *
     * @return Route
     */
    public function sse(string $pattern, string $handler): Route
    {
        return $this->addRtRoute('SSE', $pattern, $handler);
    }

    public function handleSse(
        ServerRequestInterface $request,
        Closure $write,
        Closure $close,
    ): bool {
        if (!str_contains($request->getHeaderLine('accept'), 'text/event-stream')) {
            return false;
        }

        $match = $this->matchRoute('SSE', $request);

        if ($match === null) {
            return false;
        }

        $class = $this->resolveHandlerClass($match->getRoute()->getHandler());
        $controller = $this->container->get($class);

        if (!$controller instanceof SSEController) {
            throw new RoutingException(
                "Handler '{$class}' must implement " . SSEController::class,
            );
        }

        $lastEventId = $request->getHeaderLine('Last-Event-ID');

        return $this->runSseMiddleware(
            $match->getRoute(),
            $request,
            static function () use ($controller, $write, $close, $lastEventId): void {
                $writer = new SSEWriter($write, $close, $lastEventId !== '' ? $lastEventId : null);
                $controller->stream($writer);
                $writer->markClosed();
            },
        );
    }

    /**
     * Run the SSE route's PSR-15 middlewares around the stream.
     *
     * An SSE route takes the same `->middleware(Auth::class)` an HTTP route
     * takes, and the classes are the app's own PSR-15 middlewares — there is
     * no SSE-specific contract, because an SSE request still IS a request.
     *
     * The chain's terminal handler runs the stream and answers a bare 200;
     * a middleware that refuses returns its own response without proceeding,
     * no stream byte is written, and this answers FALSE — the transport then
     * falls through to the normal HTTP pipeline, where the app's global stack
     * judges the request again and produces the proper 401 or redirect. The
     * refused middleware's own response is deliberately dropped: handleSse
     * has no response channel, and the pipeline is the honest place for one.
     *
     * @param Route $route The matched SSE route
     * @param ServerRequestInterface $request The stream request
     * @param Closure $core The stream itself; runs only if every middleware proceeds
     *
     * @return bool True when the stream ran; false when a middleware refused
     */
    private function runSseMiddleware(Route $route, ServerRequestInterface $request, Closure $core): bool
    {
        $streamed = false;

        $gated = static function () use ($core, &$streamed): void {
            $core();
            $streamed = true;
        };

        $terminal = new class ($gated, $this->responseFactory) implements RequestHandlerInterface {
            public function __construct(
                private readonly Closure $core,
                private readonly ResponseFactoryInterface $responses,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->core)();

                return $this->responses->createResponse(200);
            }
        };

        $handler = $terminal;

        foreach (array_reverse($route->getMiddlewares()) as $middleware) {
            if ($middleware instanceof Closure) {
                $handler = new class ($middleware, $handler) implements RequestHandlerInterface {
                    public function __construct(
                        private readonly Closure $middleware,
                        private readonly RequestHandlerInterface $next,
                    ) {}

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        $result = ($this->middleware)($request, $this->next);

                        if (!$result instanceof ResponseInterface) {
                            throw new RoutingException('A closure SSE middleware must answer a ResponseInterface.');
                        }

                        return $result;
                    }
                };

                continue;
            }

            $resolved = $this->container->get($middleware);

            if (!$resolved instanceof MiddlewareInterface) {
                throw new RoutingException("'{$middleware}' must implement " . MiddlewareInterface::class);
            }

            $handler = new class ($resolved, $handler) implements RequestHandlerInterface {
                public function __construct(
                    private readonly MiddlewareInterface $middleware,
                    private readonly RequestHandlerInterface $next,
                ) {}

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return $this->middleware->process($request, $this->next);
                }
            };
        }

        $handler->handle($request);

        return $streamed;
    }

    /**
     * Compile both HTTP and RT routes.
     */
    public function compile(): void
    {
        parent::compile();
        $this->compileRtRoutes();
    }

    /**
     * List all routes — HTTP and RT merged.
     *
     * @return list<array{
     *     methods: array<string>,
     *     pattern: string,
     *     name: string|null,
     *     handler: string,
     *     middlewares: array<string|Closure>,
     *     hosts: array<string>,
     *     where: array<string, string>,
     *     scope: string|null,
     * }>
     */
    public function list(): array
    {
        return array_merge(parent::list(), $this->listRtRoutes());
    }

    /**
     * Get exposed routes — HTTP and RT merged.
     *
     * @return array<string, string>
     */
    public function exposed(): array
    {
        $map = parent::exposed();

        foreach ($this->rtRoutes->getExposed() as $route) {
            $name = $route->getName();
            if ($name !== null) {
                $map[$name] = '/' . ltrim($route->getPattern(), '/');
            }
        }

        return $map;
    }

    /**
     * Match route.
     *
     * @param string $type
     * @param ServerRequestInterface $request
     *
     * @return RouteMatch|null
     */
    private function matchRoute(string $type, ServerRequestInterface $request): RouteMatch|null
    {
        if ($this->rtMatcher === null) {
            $this->compileRtRoutes();
        }

        assert($this->rtMatcher instanceof MatcherInterface);

        $segments = Path::segments($request->getUri()->getPath());
        $host = $request->getHeaderLine('host');
        $result = $this->rtMatcher->match($type, $segments, $host);

        return $result instanceof RouteMatch ? $result : null;
    }

    /**
     * Resolve a route handler (string, [class, method], or closure) to its controller class name.
     *
     * @param Closure|string|array<int, string> $handler
     *
     * @return string
     */
    private function resolveHandlerClass(Closure|string|array $handler): string
    {
        if (is_string($handler)) {
            return $handler;
        }

        if (is_array($handler)) {
            return $handler[0];
        }

        throw new RoutingException('WS/SSE handlers must be class names.');
    }

    /**
     * Add rt route.
     *
     * @param string $method
     * @param string $pattern
     * @param Closure|string $handler
     *
     * @return Route
     */
    private function addRtRoute(string $method, string $pattern, Closure|string $handler): Route
    {
        $fullPattern = $this->buildPattern($pattern);
        $segments = Path::segments($fullPattern);
        $route = new Route([$method], $fullPattern, $segments, $handler);
        $route->hosts($this->hosts);
        $this->rtRoutes->add($route);

        return $route;
    }

    /**
     * Compile rt routes.
     *
     * @return void
     */
    private function compileRtRoutes(): void
    {
        $compiler = new RouteCompiler($this->getPatterns());
        $root = $compiler->compile($this->rtRoutes);
        $this->rtMatcher = new TrieMatcher($root, $this->sealOpener(), $compiler->hosts());
    }

    /**
     * @return array<Closure|string>
     */
    private function listedMiddlewares(Route $route): array
    {
        $wsRoute = $this->wsRoutes[spl_object_id($route)] ?? null;

        return $wsRoute === null ? $route->getMiddlewares() : [...$wsRoute->getDoors(), ...$wsRoute->getMiddlewares()];
    }

    /**
     * List every registered real-time route as a plain array (for introspection).
     *
     * @return list<array{
     *     methods: array<string>,
     *     pattern: string,
     *     name: string|null,
     *     handler: string,
     *     middlewares: array<string|Closure>,
     *     hosts: array<string>,
     *     where: array<string, string>,
     *     scope: string|null,
     * }>
     */
    private function listRtRoutes(): array
    {
        $list = [];
        foreach ($this->rtRoutes->all() as $route) {
            $handler = $route->getHandler();
            if ($handler instanceof Closure) {
                $handlerString = 'Closure';
            } elseif (is_array($handler)) {
                $handlerString = $handler[0] . '@' . $handler[1];
            } else {
                $handlerString = $handler;
            }

            $list[] = [
                'methods' => $route->getMethods(),
                'pattern' => '/' . ltrim($route->getPattern(), '/'),
                'name' => $route->getName(),
                'handler' => $handlerString,
                'middlewares' => $this->listedMiddlewares($route),
                'hosts' => $route->getHosts(),
                'where' => $route->getWhere(),
                'scope' => $route->getScope()?->getName(),
            ];
        }

        return $list;
    }
}
