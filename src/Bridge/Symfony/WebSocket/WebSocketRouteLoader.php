<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Config\Loader\LoaderResolverInterface;
use Symfony\Component\Config\Resource\ResourceInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Adds the handshake route of every WebSocket path to the application's routes, so the application declares
 * nothing but its handlers, and its firewalls and access rules match the paths as they match any other.
 *
 * The routes come first: a handler's path is the handshake's, whatever the application routes there.
 */
final readonly class WebSocketRouteLoader implements LoaderInterface
{
    public const string ROUTE_PREFIX = 'swoole_bundle_websocket_';
    public const string PATH_ATTRIBUTE = '_swoole_websocket_path';

    /**
     * @param list<string> $paths
     */
    public function __construct(
        private LoaderInterface $decorated,
        private array $paths,
        private ?ResourceInterface $pathsResource = null,
    ) {}

    public function load(mixed $resource, ?string $type = null): mixed
    {
        $loaded = $this->decorated->load($resource, $type);

        if (!$loaded instanceof RouteCollection) {
            return $loaded;
        }

        $routes = new RouteCollection();

        foreach ($this->paths as $index => $path) {
            $routes->add(
                self::ROUTE_PREFIX . $index,
                new Route(
                    $path,
                    ['_controller' => WebSocketUpgradeController::class, self::PATH_ATTRIBUTE => $path],
                    methods: ['GET'],
                ),
            );
        }

        $routes->addCollection($loaded);

        if ($this->pathsResource !== null) {
            $routes->addResource($this->pathsResource);
        }

        return $routes;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $this->decorated->supports($resource, $type);
    }

    public function getResolver(): LoaderResolverInterface
    {
        return $this->decorated->getResolver();
    }

    public function setResolver(LoaderResolverInterface $resolver): void
    {
        $this->decorated->setResolver($resolver);
    }
}
