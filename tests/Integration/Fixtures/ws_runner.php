<?php

declare(strict_types=1);

/**
 * WebSocket-over-HTTP runner: a REAL phpdot Server with a WebSocket master,
 * driven through the ADAPTER a consumer of RouterRT must write — RouterRT does
 * not implement WebSocketHandlerInterface by design, so this fixture composes
 * it, and in composing it pays the two documented traps on purpose:
 *
 *   - handleWsOpen calls Hub::handleOpen() FIRST (dispatchWsOpen requires the
 *     socket to already exist — the asymmetric handshake);
 *   - handleWsMessage calls Hub::touch() (RouterRT never refreshes the Hub's
 *     liveness clock; without this, a chatty client is reaped as idle).
 *
 * One socket route behind one door; the scenario argument says
 * whether the middleware proceeds or refuses. Launched as a separate process
 * by the WsHarness tests; argv is port, scenario.
 */

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Realtime\Socket;
use PHPdot\Routing\RouterRT\Bridge\WsServerAdapter;
use PHPdot\Routing\RouterRT\Channel\SocketMessage;
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\Tests\Stubs\AppErrors;
use PHPdot\Server\Config\HttpServerConfig;
use PHPdot\Server\Config\ServerConfig;
use PHPdot\Server\Connection\ConnectionRegistry;
use PHPdot\Server\Http\HttpServer;
use PHPdot\Server\Server;

$autoload = __DIR__;
while (!is_file($autoload . '/vendor/autoload.php') && dirname($autoload) !== $autoload) {
    $autoload = dirname($autoload);
}
require $autoload . '/vendor/autoload.php';

$port = (int) ($argv[1] ?? 0);
$refuses = ($argv[2] ?? 'proceed') === 'refuse';

if ($port <= 0) {
    fwrite(STDERR, "usage: ws_runner.php <port> <proceed|refuse>\n");
    exit(1);
}

$container = new class implements Psr\Container\ContainerInterface {
    /** @var array<string, object> */
    public array $services = [];

    public function get(string $id): object
    {
        return $this->services[$id] ?? throw new RuntimeException("Service '{$id}' not found.");
    }

    public function has(string $id): bool
    {
        return isset($this->services[$id]);
    }
};

$gate = new class ($refuses) implements DoorInterface {
    public function __construct(private readonly bool $refuses) {}

    public function refusal(Socket $socket, array $params): string|null
    {
        return $this->refuses ? 'refused_by_the_fixture' : null;
    }
};

$chat = new class {
    /**
     * @return array{ok: bool}
     */
    public function message(SocketMessage $message): array
    {
        $data = is_array($message->data) ? $message->data : [];
        $message->socket->emit('echo', ['room' => $message->params['room'] ?? '', 'text' => $data['text'] ?? '']);

        return ['ok' => true];
    }
};

$container->services[$gate::class] = $gate;
$container->services[$chat::class] = $chat;

/*
 * The canonical wiring, exactly as the shipped adapter's docblock draws it:
 * the registry is the Hub's outbound seam, and WsServerAdapter is the one
 * handler served — HTTP, SSE, and WebSocket channels behind it. The wire
 * tests therefore exercise the SHIPPED class, not a fixture copy of it.
 */
$traced = new class implements Psr\Container\ContainerInterface {
    public function get(string $id): mixed
    {
        return $id === PHPdot\Contracts\Logs\TracerInterface::class ? new PHPdot\Routing\RouterRT\Tests\Stubs\RecordingTracer() : throw new LogicException($id . ' is not bound');
    }

    public function has(string $id): bool
    {
        return $id === PHPdot\Contracts\Logs\TracerInterface::class;
    }
};

$server = new Server($traced, new ServerConfig(workerNum: 1, hookFlags: SWOOLE_HOOK_ALL));
$server->attach(new HttpServer($traced, new ResponseFactory(), new HttpServerConfig(host: '127.0.0.1', port: $port)));

$registry = new ConnectionRegistry($server);

$hub = new Hub(new TableAdapter($registry), $registry);

$router = new RouterRT($container, new ResponseFactory(), $hub);

$router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
$router->ws('/chat/{room}', static function (WsRoute $rt) use ($chat): void {
    $rt->on('message', [$chat::class, 'message']);
})->door($gate::class);

$server->serve(new WsServerAdapter(http: $router, router: $router, hub: $hub));
