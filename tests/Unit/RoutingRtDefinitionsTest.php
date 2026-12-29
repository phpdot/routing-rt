<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\RouterRT\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Package\PackageManager;
use PHPdot\Realtime\Adapter\TableAdapter;
use PHPdot\Realtime\Hub;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Router;
use PHPdot\Routing\RouterRT\Bridge\WsServerAdapter;
use PHPdot\Routing\RouterRT\Message\Throttle;
use PHPdot\Routing\RouterRT\Router\RouterRT;
use PHPdot\Routing\RouterRT\RoutingRtDefinitions;
use PHPdot\Routing\RouterRT\Tests\Stubs\FakeSender;
use PHPdot\Routing\RoutingDefinitions;
use PHPdot\Server\ServerDefinitions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;

final class RoutingRtDefinitionsTest extends TestCase
{
    private const string ROUTES = __DIR__ . '/../Stubs/Routes';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_routing_rt_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function itDeclaresTheTwoIdsItReplaces(): void
    {
        $declared = new ReflectionClass(RoutingRtDefinitions::class)->getAttributes(Definitions::class)[0]->newInstance();

        self::assertSame([Router::class, ServerDefinitions::HANDLER], $declared->replaces);
    }

    #[Test]
    public function withoutItTheServerServesTheProjectsPipelineAndTheRouterIsPlain(): void
    {
        $container = $this->container(false);

        $router = $container->get(Router::class);

        self::assertInstanceOf(Router::class, $router);
        self::assertNotInstanceOf(RouterRT::class, $router);
        self::assertSame($container->get(RequestHandlerInterface::class), $container->get(ServerDefinitions::HANDLER));
    }

    #[Test]
    public function withItTheServerServesThePipelineWrappedAndTheRouterIsRouterRt(): void
    {
        $container = $this->container(true);

        self::assertInstanceOf(RouterRT::class, $container->get(Router::class));
        self::assertSame($container->get(Router::class), $container->get(RouterRT::class));
        self::assertInstanceOf(WsServerAdapter::class, $container->get(ServerDefinitions::HANDLER));
    }

    #[Test]
    public function theThrottleTakesItsLimitsFromConfig(): void
    {
        $throttle = $this->container(true, ['throttleMost' => 3])->get(Throttle::class);

        self::assertInstanceOf(Throttle::class, $throttle);
        self::assertSame(3, new ReflectionClass($throttle)->getProperty('most')->getValue($throttle));
    }

    #[Test]
    public function aNegativeFloorStopsTheBoot(): void
    {
        $this->expectException(RoutingException::class);

        $this->container(true, ['throttleFloors' => ['typing' => -1.0]]);
    }

    /**
     * Server's, routing's and (when installed) routing-rt's providers in their load order, over a project with one
     * route provider and its own pipeline.
     *
     * @param array<string, mixed> $rt
     */
    private function container(bool $installed, array $rt = []): ContainerInterface
    {
        file_put_contents($this->dir . '/routing.php', '<?php return ' . var_export(['paths' => [self::ROUTES]], true) . ';');
        file_put_contents($this->dir . '/routing-rt.php', '<?php return ' . var_export($rt, true) . ';');
        $config = new Configuration($this->dir);
        $manifest = new PackageManager($this->dir)->loadedManifest();
        $sender = new FakeSender();
        $pipeline = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new ResponseFactory()->createResponse(204);
            }
        };

        return new ContainerBuilder()
            ->addDefinitions([
                ...ServerDefinitions::definitions($config, $manifest),
                ...RoutingDefinitions::definitions($config, $manifest),
                ...($installed ? RoutingRtDefinitions::definitions($config, $manifest) : []),
                ResponseFactoryInterface::class => new ResponseFactory(),
                RequestHandlerInterface::class => $pipeline,
                Hub::class => new Hub(new TableAdapter($sender, 64, 64, maxDepartures: 64), $sender),
            ])
            ->build();
    }
}
