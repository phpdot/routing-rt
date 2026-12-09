<?php

declare(strict_types=1);

/**
 * One socket route: the path a page opens its socket on, the doors that decide who may open
 * it, the events it answers, and the middleware around each of them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Channel;

use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Route\Route;
use PHPdot\Routing\RouterRT\Contract\DoorInterface;
use PHPdot\Routing\RouterRT\Contract\MessageMiddlewareInterface;

final class WsRoute
{
    private const array RESERVED = ['ping', 'pong', 'ready', 'ack'];

    /**
     * @var list<class-string<DoorInterface>>
     */
    private array $doors = [];

    /**
     * @var list<class-string<MessageMiddlewareInterface>>
     */
    private array $middlewares = [];

    /**
     * @var array<string, WsEvent>
     */
    private array $events = [];

    /**
     * @var list<array{class-string, string}>
     */
    private array $closing = [];

    public function __construct(
        private readonly Route $route,
    ) {}

    /**
     * Registers the method that answers an event. What it returns is what the page is answered with.
     *
     * @param string $event The event's name, such as posts.read
     * @param array{class-string, string} $handler Class and method; the method receives a SocketMessage
     *
     * @throws RoutingException When the name is reserved or already registered on this route
     *
     * @return WsEvent
     */
    public function on(string $event, array $handler): WsEvent
    {
        if ($event === '' || in_array($event, self::RESERVED, true)) {
            throw new RoutingException("'{$event}' cannot be registered as a socket event: the name is reserved.");
        }

        if (isset($this->events[$event])) {
            throw new RoutingException("Socket event '{$event}' is registered twice on '{$this->route->getPattern()}'.");
        }

        return $this->events[$event] = new WsEvent($event, $handler[0], $handler[1]);
    }

    /**
     * Registers a method told when a socket of this route closes, while it is still in its rooms.
     *
     * @param array{class-string, string} $handler Class and method; the method receives a SocketClosed
     *
     * @return self
     */
    public function onClose(array $handler): self
    {
        $this->closing[] = $handler;

        return $this;
    }

    /**
     * Adds doors: each decides, once and in this order, whether a socket may open.
     *
     * @param class-string<DoorInterface> ...$doors
     *
     * @return self
     */
    public function door(string ...$doors): self
    {
        foreach ($doors as $door) {
            $this->doors[] = $door;
        }

        return $this;
    }

    /**
     * Adds middleware that runs around every message, in this order.
     *
     * @param class-string<MessageMiddlewareInterface> ...$middlewares
     *
     * @return self
     */
    public function middleware(string ...$middlewares): self
    {
        foreach ($middlewares as $middleware) {
            $this->middlewares[] = $middleware;
        }

        return $this;
    }

    /**
     * Constrains a route parameter to one of the router's named types, such as alpha or uuid.
     *
     * @param string $key The parameter's name
     * @param string $type The type's name
     *
     * @return self
     */
    public function where(string $key, string $type): self
    {
        $this->route->where($key, $type);

        return $this;
    }

    public function name(string $name): self
    {
        $this->route->name($name);

        return $this;
    }

    public function event(string $name): WsEvent|null
    {
        return $this->events[$name] ?? null;
    }

    /**
     * @return array<string, WsEvent>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    /**
     * @return list<array{class-string, string}>
     */
    public function getCloseHandlers(): array
    {
        return $this->closing;
    }

    /**
     * @return list<class-string<DoorInterface>>
     */
    public function getDoors(): array
    {
        return $this->doors;
    }

    /**
     * @return list<class-string<MessageMiddlewareInterface>>
     */
    public function getMiddlewares(): array
    {
        return $this->middlewares;
    }

    /**
     * @return array<string, string>
     */
    public function getWhere(): array
    {
        return $this->route->getWhere();
    }
}
