<?php

declare(strict_types=1);

/**
 * Installing routing-rt means wanting socket and SSE routes: the router becomes RouterRT, mounted as phpdot/routing
 * mounts its own, and the server serves the project's pipeline wrapped in WsServerAdapter. The pipeline itself stays
 * the project's.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\Config\RoutingConfig;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\RouteDiscovery;
use PHPdot\Routing\Router;
use PHPdot\Routing\RouterRT\Bridge\WsServerAdapter;
use PHPdot\Routing\RouterRT\Config\RoutingRtConfig;
use PHPdot\Routing\RouterRT\Message\Throttle;
use PHPdot\Routing\RouterRT\Router\OpenGate;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RoutingDefinitions;
use PHPdot\Server\ServerDefinitions;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Definitions(replaces: [Router::class, ServerDefinitions::HANDLER])]
final class RoutingRtDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $routing = $config->dto('routing', RoutingConfig::class);
        $rt = $config->dto('routing-rt', RoutingRtConfig::class);

        return [
            Router::class => singleton(static fn(ContainerInterface $c): RouterRT => RoutingDefinitions::mounted(
                new RouterRT(self::get($c, ContainerInterface::class), self::get($c, ResponseFactoryInterface::class), self::get($c, Hub::class), new OpenGate($rt->openGateSeconds)),
                $routing,
                self::get($c, RouteDiscovery::class),
                $manifest,
            )),
            RouterRT::class => singleton(static function (ContainerInterface $c): RouterRT {
                $router = self::get($c, Router::class);

                return $router instanceof RouterRT ? $router : throw new RoutingException('The router is not RouterRT: another package replaced it.');
            }),
            Throttle::class => singleton(static fn(): Throttle => new Throttle($rt->throttleMost, $rt->throttleFloor, $rt->throttleFloors, $rt->throttleRemembered)),
            ServerDefinitions::HANDLER => singleton(static fn(ContainerInterface $c): WsServerAdapter => new WsServerAdapter(
                self::get($c, RequestHandlerInterface::class),
                self::get($c, RouterRT::class),
                self::get($c, Hub::class),
            )),
        ];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function get(ContainerInterface $container, string $type): object
    {
        $entry = $container->get($type);

        return $entry instanceof $type ? $entry : throw new RoutingException("The container entry {$type} is not one.");
    }
}
