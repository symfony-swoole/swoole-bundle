<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\WebSocketHandlersPass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\Configuration;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\SwooleExtension;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket\WebSocketRouteLoader;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\WebSocket\Server\Handlers;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketServer;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketConnections;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(Configuration::class)]
#[CoversClass(SwooleExtension::class)]
#[CoversClass(WebSocketHandlersPass::class)]
final class WebSocketConfigurationTest extends TestCase
{
    public function testIsOffUnlessConfigured(): void
    {
        $config = $this->process([]);

        self::assertFalse($config['http_server']['websocket']['enabled']);

        $container = $this->load([]);
        self::assertFalse($container->hasDefinition(WebSocketServer::class));
        self::assertFalse($container->hasAlias(WebSocketConnections::class));
        self::assertSame([], $container->getParameter(ContainerConstants::PARAM_WEBSOCKET_PATHS));
        self::assertSame([], $container->getDefinition(Sockets::class)->getMethodCalls());
    }

    public function testHasAPortOfItsOwnAndDefaults(): void
    {
        $config = $this->process(['websocket' => true]);

        self::assertSame([
            'enabled' => true,
            'host' => '0.0.0.0',
            'port' => 9502,
            'handlers' => [],
            'settings' => [
                'max_frame_size' => 262144,
                'ping_interval' => 25,
                'idle_timeout' => 60,
                'subprotocols' => [],
                'buffer_high_watermark' => 1048576,
                'buffer_low_watermark' => 65536,
                'max_connections' => 10000,
                'max_pending_messages' => 1024,
            ],
        ], $config['http_server']['websocket']);
    }

    public function testAHandlerIsAServiceIdOrAServiceWithOptionsAndItsPathIsKeptAsWritten(): void
    {
        $config = $this->process(['websocket' => ['handlers' => [
            '/live-feed' => 'app.live',
            '/Chat_Room' => ['service' => 'app.chat', 'concurrent' => true],
        ]]]);

        self::assertSame([
            '/live-feed' => ['service' => 'app.live', 'concurrent' => false],
            '/Chat_Room' => ['service' => 'app.chat', 'concurrent' => true],
        ], $config['http_server']['websocket']['handlers']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsThatAreNotOne(): iterable
    {
        yield 'no leading slash' => ['live'];
        yield 'a query string' => ['/live?room=1'];
        yield 'a placeholder' => ['/live/{room}'];
        yield 'a fragment' => ['/live#top'];
        yield 'whitespace' => ['/live feed'];
    }

    #[DataProvider('pathsThatAreNotOne')]
    public function testAHandlersPathIsAPlainPath(string $path): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('A WebSocket handler path starts with a slash');

        $this->process(['websocket' => ['handlers' => [$path => 'app.live']]]);
    }

    public function testTheLowWatermarkIsBelowTheHighOne(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('buffer_low_watermark must be below buffer_high_watermark');

        $this->process(['websocket' => ['settings' => [
            'buffer_high_watermark' => 1000,
            'buffer_low_watermark' => 1000,
        ]]]);
    }

    #[DataProvider('dispatchModesThatScatterAConnection')]
    public function testRefusesADispatchModeThatGivesAConnectionsFramesToDifferentWorkers(string $mode): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(sprintf('dispatch_mode "%s"', $mode));

        $this->load(['websocket' => true, 'settings' => ['dispatch_mode' => $mode]]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dispatchModesThatScatterAConnection(): iterable
    {
        yield 'round robin' => ['round_robin'];
        yield 'preemptive' => ['preemptive'];
    }

    public function testRegistersTheSocketAndTheHandlersOfTheConfigurationAndOfTheTag(): void
    {
        $container = $this->load(['websocket' => [
            'port' => 9600,
            'handlers' => ['/configured' => ['service' => 'app.configured', 'concurrent' => true]],
        ]]);
        $container->register('app.configured');
        $container->register('app.tagged')
            ->addTag(ContainerConstants::TAG_WEBSOCKET_HANDLER, ['path' => '/tagged'])
            ->addTag(ContainerConstants::TAG_WEBSOCKET_HANDLER, ['path' => '/also', 'concurrent' => true]);

        new WebSocketHandlersPass()->process($container);

        $socketCalls = $container->getDefinition(Sockets::class)->getMethodCalls();
        self::assertSame('changeWebSocketSocket', $socketCalls[0][0]);
        self::assertSame(['0.0.0.0', 9600], $socketCalls[0][1][0]->getArguments());

        $paths = ['/also', '/configured', '/tagged'];
        self::assertSame($paths, $container->getParameter(ContainerConstants::PARAM_WEBSOCKET_PATHS));
        self::assertSame($paths, $container->getDefinition(WebSocketRouteLoader::class)->getArgument('$paths'));
        self::assertFalse($container->hasParameter(WebSocketHandlersPass::PARAM_CONFIGURED_HANDLERS));

        $handlers = $container->getDefinition(Handlers::class);
        self::assertSame(
            ['/also' => true, '/configured' => true, '/tagged' => false],
            $handlers->getArgument('$concurrentByPath'),
        );
        self::assertInstanceOf(Reference::class, $handlers->getArgument('$locator'));
        self::assertTrue($container->hasAlias(WebSocketConnections::class));
    }

    public function testAPathHasOneHandler(): void
    {
        $container = $this->load(['websocket' => ['handlers' => ['/live' => 'app.first']]]);
        $container->register('app.first');
        $container->register('app.second')
            ->addTag(ContainerConstants::TAG_WEBSOCKET_HANDLER, ['path' => '/live']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The WebSocket path "/live" has two handlers, "app.second" and "app.first"');

        new WebSocketHandlersPass()->process($container);
    }

    public function testTheConfigurationMayRepeatTheAttributeOfItsOwnService(): void
    {
        $container = $this->load(['websocket' => ['handlers' => [
            '/live' => ['service' => 'app.live', 'concurrent' => true],
        ]]]);
        $container->register('app.live')
            ->addTag(ContainerConstants::TAG_WEBSOCKET_HANDLER, ['path' => '/live']);

        new WebSocketHandlersPass()->process($container);

        self::assertSame(
            ['/live' => true],
            $container->getDefinition(Handlers::class)->getArgument('$concurrentByPath'),
        );
    }

    public function testATaggedHandlerNeedsAPlainPath(): void
    {
        $container = $this->load(['websocket' => true]);
        $container->register('app.tagged')
            ->addTag(ContainerConstants::TAG_WEBSOCKET_HANDLER, ['path' => 'live']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The WebSocket handler "app.tagged" needs a path that starts with a slash');

        new WebSocketHandlersPass()->process($container);
    }

    /**
     * @param array<string, mixed> $httpServer
     * @return array<string, mixed>
     */
    private function process(array $httpServer): array
    {
        return new Processor()->processConfiguration(
            Configuration::fromTreeBuilder(),
            [['http_server' => $httpServer]],
        );
    }

    /**
     * @param array<string, mixed> $httpServer
     */
    private function load(array $httpServer): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('kernel.logs_dir', sys_get_temp_dir());
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        new SwooleExtension()->load([['http_server' => $httpServer]], $container);

        return $container;
    }
}
