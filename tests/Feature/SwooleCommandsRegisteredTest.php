<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class SwooleCommandsRegisteredTest extends ServerTestCase
{
    public function testSwooleCommandsRegisteredCallViaProcess(): void
    {
        $listCommands = $this->createConsoleProcess(['list', 'swoole']);

        $listCommands->setTimeout(self::coverageEnabled() ? 10 : 3);
        $listCommands->run();

        $this->assertProcessSucceeded($listCommands);
        $this->assertSwooleCommandsRegistered($listCommands->getOutput());
    }

    public function testSwooleCommandsRegisteredWithCacheClear(): void
    {
        $this->assertSwooleCommandsRegisteredAfterCacheClear([]);
    }

    public function testSwooleCommandsRegisteredWithCacheClearAppEnvProdAppDebugOff(): void
    {
        $this->assertSwooleCommandsRegisteredAfterCacheClear(['environment' => 'prod', 'debug' => false]);
    }

    public function testSwooleCommandsRegisteredWithCacheClearAppEnvExceptionHandlerCustom(): void
    {
        $this->assertSwooleCommandsRegisteredAfterCacheClear(['environment' => 'exception_handler_custom']);
    }

    public function testSwooleCommandsRegisteredWithCacheClearAppEnvSession(): void
    {
        $this->assertSwooleCommandsRegisteredAfterCacheClear(['environment' => 'session_factory']);
    }

    public function assertSwooleCommandsRegistered(string $output): void
    {
        self::assertStringContainsString('swoole:server:profile', $output);
        self::assertStringContainsString('swoole:server:reload', $output);
        self::assertStringContainsString('swoole:server:restart', $output);
        self::assertStringContainsString('swoole:server:run', $output);
        self::assertStringContainsString('swoole:server:start', $output);
        self::assertStringContainsString('swoole:server:stop', $output);
        self::assertStringContainsString('swoole:server:status', $output);
        self::assertStringContainsString('swoole:debug:service-pools', $output);
    }

    /**
     * Symfony 8.2 resets the container when cache:clear reboots the kernel, so the application that ran
     * cache:clear cannot build services any more. A new kernel boots from the rebuilt cache, like the next
     * bin/console call does.
     *
     * @param array{environment?: string, debug?: bool} $options
     */
    private function assertSwooleCommandsRegisteredAfterCacheClear(array $options): void
    {
        $commandTester = new CommandTester(new Application(self::createKernel($options))->find('cache:clear'));
        $commandTester->execute([]);
        self::assertSame(0, $commandTester->getStatusCode());

        $commandTester = new CommandTester(new Application(self::createKernel($options))->find('list'));
        $commandTester->execute(['swoole']);

        self::assertSame(0, $commandTester->getStatusCode());
        $this->assertSwooleCommandsRegistered($commandTester->getDisplay());
    }
}
