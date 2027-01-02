<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\WebSocket;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket\WebSocketRouteLoader;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket\WebSocketUpgradeController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(WebSocketRouteLoader::class)]
final class WebSocketRouteLoaderTest extends TestCase
{
    public function testPutsAHandshakeRouteForEveryPathInFrontOfTheApplicationsRoutes(): void
    {
        $applicationRoutes = new RouteCollection();
        $applicationRoutes->add('catch_all', new Route('/{anything}', ['_controller' => 'app'], ['anything' => '.*']));
        $applicationRoutes->addResource(new FileResource(__FILE__));
        $pathsResource = new ContainerParametersResource(['paths' => ['/live', '/feed']]);

        $loader = new WebSocketRouteLoader($this->loaderOf($applicationRoutes), ['/live', '/feed'], $pathsResource);
        $routes = $loader->load('routes.php');

        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame(
            [WebSocketRouteLoader::ROUTE_PREFIX . '0', WebSocketRouteLoader::ROUTE_PREFIX . '1', 'catch_all'],
            array_keys($routes->all()),
        );

        $matcher = new UrlMatcher($routes, new RequestContext());
        $match = $matcher->match('/live');
        self::assertSame(WebSocketUpgradeController::class, $match['_controller']);
        self::assertSame('/live', $match[WebSocketRouteLoader::PATH_ATTRIBUTE]);
        self::assertSame('app', $matcher->match('/live/more')['_controller']);

        self::assertSame(['GET'], $routes->get(WebSocketRouteLoader::ROUTE_PREFIX . '0')?->getMethods());
        self::assertContains($pathsResource, $routes->getResources());
        self::assertCount(2, $routes->getResources(), 'The resources of the application\'s routes are kept.');
    }

    public function testLeavesAloneWhatIsNoRouteCollection(): void
    {
        $loader = new WebSocketRouteLoader($this->loaderOf('not routes'), ['/live']);

        self::assertSame('not routes', $loader->load('anything'));
        self::assertTrue($loader->supports('anything'));
    }

    private function loaderOf(mixed $loaded): Loader
    {
        return new class ($loaded) extends Loader {
            public function __construct(private readonly mixed $loaded)
            {
                parent::__construct();
            }

            public function load(mixed $resource, ?string $type = null): mixed
            {
                return $this->loaded;
            }

            public function supports(mixed $resource, ?string $type = null): bool
            {
                return true;
            }
        };
    }
}
