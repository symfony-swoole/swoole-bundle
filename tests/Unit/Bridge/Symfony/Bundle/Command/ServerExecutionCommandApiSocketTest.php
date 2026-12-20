<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command\ServerExecutionCommand;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\Server\Configurator\Configurator;
use SwooleBundle\SwooleBundle\Server\DefaultHttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\HttpServerFactory;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * The API server can reload and shut down the server and has no authentication, so the host it binds to
 * is what keeps it off public interfaces.
 */
#[CoversClass(ServerExecutionCommand::class)]
final class ServerExecutionCommandApiSocketTest extends TestCase
{
    private const string CONFIGURED_API_HOST = '127.0.0.1';
    private const int CONFIGURED_API_PORT = 9200;

    public function testBindsTheApiServerToTheConfiguredHost(): void
    {
        $sockets = $this->prepare(apiEnabled: true, input: []);

        self::assertSame('127.0.0.1:9200', $sockets->getApiSocket()->addressPort());
    }

    public function testBindsTheApiServerTurnedOnWithTheApiOptionToTheConfiguredHost(): void
    {
        $sockets = $this->prepare(apiEnabled: false, input: ['--api' => true]);

        self::assertSame('127.0.0.1:9200', $sockets->getApiSocket()->addressPort());
    }

    public function testTheApiHostAndPortOptionsOverrideTheConfiguration(): void
    {
        $sockets = $this->prepare(apiEnabled: true, input: ['--api-host' => '0.0.0.0', '--api-port' => '9201']);

        self::assertSame('0.0.0.0:9201', $sockets->getApiSocket()->addressPort());
    }

    public function testStartsNoApiServerUnlessItIsTurnedOn(): void
    {
        $sockets = $this->prepare(apiEnabled: false, input: ['--api-host' => '0.0.0.0']);

        self::assertFalse($sockets->hasApiSocket());
    }

    /**
     * @param array<string, bool|string> $input
     */
    private function prepare(bool $apiEnabled, array $input): Sockets
    {
        $swoole = $this->createStub(Swoole::class);
        $swoole->method('cpuCoresCount')->willReturn(1);
        $swoole->method('supportsRunningMode')->willReturn(true);
        $sockets = new Sockets(
            new Socket(),
            $apiEnabled ? new Socket(self::CONFIGURED_API_HOST, self::CONFIGURED_API_PORT) : null,
        );
        $configuration = new DefaultHttpServerConfiguration($swoole, $sockets);

        $command = new class (
            new HttpServerFactory($swoole),
            new HttpServer($configuration),
            $configuration,
            $this->createStub(Configurator::class),
            new ParameterBag([
                'kernel.project_dir' => sys_get_temp_dir(),
                'swoole.http_server.trusted_hosts' => [],
                'swoole.http_server.trusted_proxies' => [],
                'swoole.http_server.api.host' => self::CONFIGURED_API_HOST,
                'swoole.http_server.api.port' => self::CONFIGURED_API_PORT,
            ]),
            $this->createStub(Bootable::class),
        ) extends ServerExecutionCommand {
            public function prepare(HttpServerConfiguration $configuration, InputInterface $input): void
            {
                $this->prepareServerConfiguration($configuration, $input);
            }
        };

        $command->prepare($configuration, new ArrayInput($input, $command->getDefinition()));

        return $sockets;
    }
}
