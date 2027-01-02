<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass;

use Override;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\Configuration;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket\WebSocketRouteLoader;
use SwooleBundle\SwooleBundle\WebSocket\Server\Handlers;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Puts the WebSocket handlers together: the ones of swoole.http_server.websocket.handlers and the services tagged
 * through #[AsWebSocketHandler], a path each.
 *
 * The paths become a parameter: the handshake routes are made from it, and it is what tells a cached route
 * collection that the handlers changed.
 */
final class WebSocketHandlersPass implements CompilerPassInterface
{
    public const string PARAM_CONFIGURED_HANDLERS = 'swoole_bundle.websocket.configured_handlers';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(Handlers::class)) {
            return;
        }

        /** @var array<string, array{service: string, concurrent: bool}> $configured */
        $configured = $container->getParameter(self::PARAM_CONFIGURED_HANDLERS);
        $container->getParameterBag()->remove(self::PARAM_CONFIGURED_HANDLERS);

        $services = [];
        $concurrentByPath = [];

        foreach ($container->findTaggedServiceIds(ContainerConstants::TAG_WEBSOCKET_HANDLER) as $id => $tags) {
            foreach ($tags as $tag) {
                $path = $tag['path'] ?? null;

                if (!Configuration::isWebSocketPath($path)) {
                    throw new InvalidConfigurationException(sprintf(
                        'The WebSocket handler "%s" needs a path that starts with a slash and has neither a query '
                        . 'string nor a placeholder, got %s.',
                        $id,
                        var_export($path, true),
                    ));
                }

                $this->assertPathIsFree($services, $path, $id);
                $services[$path] = $id;
                $concurrentByPath[$path] = (bool) ($tag['concurrent'] ?? false);
            }
        }

        // What the configuration says about a path wins over the attribute of the same service.
        foreach ($configured as $path => $handler) {
            if (($services[$path] ?? $handler['service']) !== $handler['service']) {
                $this->assertPathIsFree($services, $path, $handler['service']);
            }

            $services[$path] = $handler['service'];
            $concurrentByPath[$path] = $handler['concurrent'];
        }

        ksort($services);
        ksort($concurrentByPath);

        $references = array_map(static fn(string $id): Reference => new Reference($id), $services);

        $container->getDefinition(Handlers::class)
            ->setArgument('$locator', ServiceLocatorTagPass::register($container, $references))
            ->setArgument('$concurrentByPath', $concurrentByPath);

        $paths = array_keys($services);
        $container->setParameter(ContainerConstants::PARAM_WEBSOCKET_PATHS, $paths);

        if (!$container->hasDefinition(WebSocketRouteLoader::class)) {
            return;
        }

        $container->getDefinition(WebSocketRouteLoader::class)
            ->setArgument('$paths', $paths)
            ->setArgument(
                '$pathsResource',
                new Definition(
                    ContainerParametersResource::class,
                    [[ContainerConstants::PARAM_WEBSOCKET_PATHS => $paths]],
                ),
            );
    }

    /**
     * @param array<string, string> $services
     */
    private function assertPathIsFree(array $services, string $path, string $id): void
    {
        if (!isset($services[$path])) {
            return;
        }

        throw new InvalidConfigurationException(sprintf(
            'The WebSocket path "%s" has two handlers, "%s" and "%s". A path has one.',
            $path,
            $services[$path],
            $id,
        ));
    }
}
