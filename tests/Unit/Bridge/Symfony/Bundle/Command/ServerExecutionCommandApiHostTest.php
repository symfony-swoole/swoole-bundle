<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerExecutionCommand;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\Server\Configurator\Configurator;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\HttpServerFactory;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

#[CoversClass(ServerExecutionCommand::class)]
final class ServerExecutionCommandApiHostTest extends TestCase
{
    public function testApiServerUsesConfiguredHostWhenEnabledByOption(): void
    {
        $sockets = $this->resolveSockets(
            ['--api' => true, '--api-port' => '9300'],
            ['swoole.http_server.api.host' => '127.0.0.1'],
        );

        self::assertTrue($sockets->hasApiSocket());
        self::assertSame('127.0.0.1', $sockets->getApiSocket()->host());
        self::assertSame(9300, $sockets->getApiSocket()->port());
    }

    public function testApiServerUsesConfiguredHostWhenAlreadyEnabled(): void
    {
        $sockets = $this->resolveSockets(
            ['--api-port' => '9300'],
            ['swoole.http_server.api.host' => '127.0.0.1'],
            new Socket('127.0.0.1', 9200),
        );

        self::assertTrue($sockets->hasApiSocket());
        self::assertSame('127.0.0.1', $sockets->getApiSocket()->host());
        self::assertSame(9300, $sockets->getApiSocket()->port());
    }

    public function testApiHostOptionOverridesConfiguredHost(): void
    {
        $sockets = $this->resolveSockets(
            ['--api' => true, '--api-host' => 'localhost', '--api-port' => '9300'],
            ['swoole.http_server.api.host' => '127.0.0.1'],
        );

        self::assertTrue($sockets->hasApiSocket());
        self::assertSame('localhost', $sockets->getApiSocket()->host());
        self::assertSame(9300, $sockets->getApiSocket()->port());
    }

    public function testApiServerIsNotCreatedWithoutApiOptionOrSocket(): void
    {
        $sockets = $this->resolveSockets([], ['swoole.http_server.api.host' => '127.0.0.1']);

        self::assertFalse($sockets->hasApiSocket());
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $parameters
     */
    private function resolveSockets(array $input, array $parameters, ?Socket $apiSocket = null): Sockets
    {
        $sockets = new Sockets(new Socket('127.0.0.1', 9501), $apiSocket);
        $serverConfiguration = $this->createStub(HttpServerConfiguration::class);
        $serverConfiguration->method('getSockets')->willReturn($sockets);
        $serverConfiguration->method('hasPublicDir')->willReturn(false);

        $parameterBag = new ParameterBag($parameters + [
            'kernel.project_dir' => '/tmp/swoole-bundle-project',
            'swoole.http_server.api.port' => 9200,
            'swoole.http_server.trusted_hosts' => [],
            'swoole.http_server.trusted_proxies' => [],
        ]);

        /** @var HttpServerFactory $httpServerFactory */
        $httpServerFactory = (new ReflectionClass(HttpServerFactory::class))->newInstanceWithoutConstructor();
        /** @var HttpServer $httpServer */
        $httpServer = (new ReflectionClass(HttpServer::class))->newInstanceWithoutConstructor();

        $command = new class (
            $httpServerFactory,
            $httpServer,
            $serverConfiguration,
            $this->createStub(Configurator::class),
            $parameterBag,
            $this->createStub(Bootable::class),
        ) extends ServerExecutionCommand {
            public function resolve(HttpServerConfiguration $configuration, InputInterface $input): void
            {
                $this->prepareServerConfiguration($configuration, $input);
            }
        };

        $definition = $command->getDefinition();
        $arrayInput = new ArrayInput($input, $definition);
        $arrayInput->bind($definition);
        $command->resolve($serverConfiguration, $arrayInput);

        return $sockets;
    }
}
