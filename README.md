# phpdot/routing-rt

Real-time routing for WebSocket and SSE, layered on [phpdot/routing](https://github.com/phpdot/routing).
`RouterRT` extends the HTTP `Router` and adds `ws()` and `sse()` alongside `get()`/`post()`, so the same
router — and the same groups, middleware, names, and parameter constraints — serves HTTP, WebSocket, and
Server-Sent Events. WebSocket channels dispatch through [phpdot/realtime](https://github.com/phpdot/realtime);
SSE streams through an `SSEWriter`.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Architecture](#architecture)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `phpdot/contracts` | `^0.8` |
| `phpdot/error` | `^0.8` |
| `phpdot/realtime` | `^0.8` |
| `phpdot/routing` | `^0.8` |
| `phpdot/server` | `^0.8` |
| `psr/container` | `^2.0` |
| `psr/http-factory` | `^1.0` |
| `psr/http-message` | `^2.0` |
| `psr/http-server-handler` | `^1.0` |
| `psr/http-server-middleware` | `^1.0` |

`phpdot/container` is a dev-only suggestion: the container attributes are inert until a phpdot application
reflects them.

## Installation

```bash
composer require phpdot/routing-rt
```

## Usage

```php
use PHPdot\Routing\RouterRT\Channel\WsRoute;
use PHPdot\Routing\RouterRT\Door\SameOrigin;
use PHPdot\Routing\RouterRT\Router\RouterRT;

$app = new RouterRT($container, $responseFactory, $hub);

// HTTP — exactly the phpdot/routing API
$app->get('/posts/{id}', [PostsController::class, 'show']);

// The socket a page opens, and the events it answers
$app->ws('/rt', function (WsRoute $rt): void {
    $rt->on('posts.read', [PostsSocket::class, 'read']);
    $rt->on('posts.typing', [PostsSocket::class, 'typing'])->noAck();
    $rt->onClose([PostsSocket::class, 'left']);
})
    ->door(SameOrigin::class, SignedIn::class)
    ->middleware(Throttle::class);

// SSE
$app->sse('/dashboard/{id:int}', [DashboardController::class, 'stream']);
```

### One socket per page

A page opens **one** socket and uses it for everything: it joins and leaves rooms by sending
events, not by opening more connections. A socket route is therefore only the door — who may open
a socket on that path — and the list of events that socket answers.

### Doors

A door decides, once, whether a socket may open. Doors are asked in order; the first that
answers a reason refuses the socket.

```php
final readonly class SignedIn implements DoorInterface
{
    public function refusal(Socket $socket, array $params): string|null
    {
        $user = /* read the session from $socket->request() */;

        if ($user === null) {
            return 'not_signed_in';
        }

        $socket->identify(new SocketIdentity('user:' . $user->id, ['workspace_id' => $user->workspaceId]));
        $socket->tag('session', $sessionId);
        $socket->subscribe('u:' . $user->id);

        return null;
    }
}
```

- A door is where the application says **who the socket belongs to** and which rooms it starts
  in: nothing else runs at open.
- A refused socket is closed with code **4403** — final, the page must not reconnect — and the
  reason is logged as `realtime.refused` on the `security` channel with the Origin and the
  path. The reason is never sent to the client.
- A door that finds nobody signed in throws what an HTTP request would answer 401 with (an
  exception whose `getStatusCode()` is 401, such as phpdot/iam's `NotSignedIn`): the socket is
  closed with **4401**, final too, so the page asks its reader to sign in again. It is logged as
  `realtime.refused` with the reason `not_signed_in`.
- A door that fails, thrown from or not even built (a database connection waited for in vain),
  lets nobody in, but it refused nobody either: the socket is closed with **1011**, the page
  tries again, and it is logged as `realtime.door_failed`. The transport asks
  `refusedWith($fd)` for the code.
- An admitted socket is sent `ready`.
- Frames that arrive while the doors are still deciding wait for the decision; nothing is
  handled for a socket no door has admitted.
- `Door\SameOrigin` ships with the package: the page's `Origin` must be the router's base URL
  (`Router::setBaseUrl()`). A socket route on a host pattern (`$router->host('{workspace}.example.com')`)
  expects the base URL's scheme and port with the host its route matched, built from the pattern and the
  matched values (`RouterRT::matchedHost()`); the `Host` header is never copied into it. A socket route's
  host is matched like an HTTP route's, and its values reach the doors and handlers with the path's.
  A socket has no `CurrentRoute`, so `url()` called while handling a socket's message does not take the
  host's values by itself: give them from the message's parameters.
- `$app->ws('/rt', ...)->host('{workspace}.example.com')` puts one socket route on a host. The same path may be
  a socket on several hosts, each with its own doors and message middleware, as an HTTP path may be a route on
  several.

### Events

```php
final readonly class PostsSocket
{
    public function read(SocketMessage $message): PostDto|ErrorBag
    {
        // $message->event, ->data (any JSON value), ->socket, ->params, ->identity
    }
}
```

The page sends `{"event": "posts.read", "data": …, "ack": 7}`. **What the method returns is the
answer**, sent as an `ack` frame when the page gave an `ack` id:

| The handler | The page receives |
|---|---|
| returns a value | `{"ack": 7, "result": …}` |
| returns an `ErrorBag` | `{"ack": 7, "errors": […]}` |
| throws | `{"ack": 7, "errors": [the application's `failed` code]}` — logged as `realtime.frame_failed`, its message never sent |
| is not registered for that event | `{"ack": 7, "errors": [the application's `eventUnknown` code]}` |

The package defines no error codes: the application gives the router its own two before it
registers a socket route, and their texts are the application's.

```php
$router->wsErrors(eventUnknown: AppErrors::EVENT_UNKNOWN, failed: AppErrors::FAILED);
```

### Socket routes in a route provider

A route provider that serves a socket implements `SocketRouteProviderInterface`: the router mounts
its `routes()` as always, then asks `sockets(RouterRT $router)` for its socket routes, so one
provider holds every route of what it serves.

### The as-of question

A page that holds records asks, once it is `ready`, which of them changed since the version it
has: one message, `live.as_of`, whose data maps each collection to its part of the question.
Each collection's part goes to the method its module registered, as the socket's actor; the answer
maps each collection to what its method returned. It is one message, so the route's message
middleware runs once for the whole question, whose data it is given, however many collections it
names: what a middleware looks up of who is asking is looked up once, and only what it lets
through is asked. A collection no method answers for is left out; one method's `ErrorBag` answers the
whole question.

```php
$app->ws('/rt', function (WsRoute $rt): void {
    $rt->asOf('blog.posts', [PostsPartials::class, 'asOf']);
});
```

```json
{"event": "live.as_of", "data": {"blog.posts": [["p1", "2026-01-01T00:00:00.000000Z"]]}, "ack": 3}
{"ack": 3, "result": {"blog.posts": [{"id": "p1", "title": "…", "modified_at": "…"}]}}
```

The name `live.as_of` is reserved: `on()` refuses it.

The errors list has the same shape as an HTTP JSON error. `->noAck()` marks a fire-and-forget
event — typing, activity — that is never answered. `ping` is answered `pong` by the router.

`$message->identity` is what a door recorded with `$socket->identify()`: it lives in the
worker's memory and is never sent to anyone. Its `id` is the actor the socket's messages run
as, in the platform's actor format (`user:42`); a socket no door identified is the `guest`.
When the container binds `PHPdot\Contracts\Security\ActorRunnerInterface` (`phpdot/iam` does),
every message, through its middleware, and every close handler runs as that actor, so the
services it calls are asked by the socket's user and a guest is refused the normal way. An id
that names nobody fails the message; its handler does not run. Handlers take the user from it, never from a
session — a socket outlives many requests.

### Tracing

When the container binds `PHPdot\Contracts\Logs\TraceKernelInterface` (`phpdot/logs` does), a
socket has one trace for its whole life. Opening it is the unit of work `socket open`, which
continues the upgrade request's `traceparent` header when it carries one. Every message is its
own span `socket <event>` under it (`socket unknown event` for an event nobody registered, so a
page never names a span; `ping` opens none), and the close handlers run in `socket close`. A
handler that throws ends its span in error.

### Message middleware

```php
final readonly class StillValid implements MessageMiddlewareInterface
{
    public function process(SocketMessage $message, Closure $next): mixed
    {
        return $this->stands($message->identity) ? $next($message) : $this->ended($message->socket);
    }
}
```

Runs around every message, in the order given; what it returns is answered in the handler's
place. `$message->answers` is false for a `noAck()` event.

### Throttle

`Message\Throttle` holds one socket to what a page would ever do, in the worker's memory — a
socket lives on one worker, so nothing is asked of a store:

| Limit | Default | What happens |
|---|---|---|
| Frames unanswered at once | 10 | the next one closes the socket with `4429` |
| The same fire-and-forget frame again | not within 0.04s | dropped, the handler never runs |
| An event given its own floor | — | the same, for that event, answered or not |

In a phpdot application the limits come from `config/routing-rt.php`:

```php
return [
    'throttleMost' => 10,
    'throttleFloor' => 0.04,
    'throttleFloors' => ['presence' => 1.0],
    'throttleRemembered' => 64,
    'openGateSeconds' => 10.0,   // how long a frame waits for its socket's open to be decided
];
```

"The same frame" is the same event with the same data, so an activity's stop is never lost to
the start just before it. 64 frames are remembered for one socket before it starts over. A
limit across servers — thirty posts a minute for one user — is not this middleware's: it needs
a shared store.

### Closing

`onClose()` handlers receive a `SocketClosed` (socket, params, identity, rooms) **before** the
socket leaves its rooms. One that throws is logged as `realtime.close_failed` and never keeps
the socket standing.

### Serving it

In a phpdot application installing the package is the whole step. Its provider (`RoutingRtDefinitions`) declares
that it replaces two ids: `Router::class` becomes `RouterRT`, mounted from `config/routing.php` as phpdot/routing
mounts its own, and the server's `server.handler` becomes `WsServerAdapter` over the project's
`RequestHandlerInterface`. The pipeline and its order stay the project's. The project still calls `wsErrors()` with
its own error codes before its first `ws()` route. By hand:

```php
$server->serve(new WsServerAdapter(http: $pipeline, router: $router, hub: $hub));
```

`http` is the application's whole HTTP pipeline, ending in the router; the adapter never sends
an HTTP request straight to the router.

`list()` returns every route (HTTP, WS, SSE); `compile()` compiles them all.

## Architecture

`RouterRT` extends the HTTP `Router`, so HTTP dispatch is unchanged, and one binding can make it
the application's router everywhere.

```mermaid
graph TD
    OPEN["Socket opens on /rt"] --> DOORS["Doors, in order<br/><br/>SameOrigin · SignedIn"]
    DOORS -->|"a reason"| REFUSED["close 4403 + security log"]
    DOORS -->|"all pass"| READY["ready"]
    READY --> FRAME["{event, data, ack}"]
    FRAME --> MW["Message middleware"]
    MW --> HANDLER["The method registered for the event"]
    HANDLER --> ACK["ack: result or errors"]
    CLOSE["Socket closes"] --> ONCLOSE["onClose handlers"] --> HUB["Hub drops it from its rooms"]
```

## Testing

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # All three
```

## License

MIT.

**This repository is a read-only mirror**, generated by CI from
[phpdot/monorepo](https://github.com/phpdot/monorepo). [Pull requests](https://github.com/phpdot/monorepo/pulls)
and [issues](https://github.com/phpdot/monorepo/issues) belong in the monorepo.
