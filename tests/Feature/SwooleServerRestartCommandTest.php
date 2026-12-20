<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use Swoole\Coroutine;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Server\Runtime\Watch\ProcessTree;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use Symfony\Component\Process\Process;

/**
 * swoole:server:restart replaces a daemonized server with a new master, and leaves it alone when the new
 * one cannot even be configured.
 *
 * A new master is what tells a restart from a reload: a reload keeps the master and forks new workers
 * from it, so they run what it had loaded, from wherever it was started. The pid in the pid file is the
 * master's, so a restart is asserted by that pid changing and the old master's tree being gone.
 */
final class SwooleServerRestartCommandTest extends ServerTestCase
{
    /**
     * The blocking route, held for less than swoole's default max_wait_time of three seconds, so the
     * old server waits for it rather than cutting it off.
     *
     * usleep() rather than a coroutine sleep, for the reason SwooleServerStopLeavesNothingBehindTest
     * gives: this environment runs without coroutines, where a coroutine sleep does not hold the worker.
     */
    private const string SLOW_ROUTE = '/test/blocking/1500';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
    }

    public function testRestartReplacesTheRunningServerWithANewMaster(): void
    {
        $this->startServer();
        $oldMaster = $this->masterPid();
        $oldTree = new ProcessTree()->of($oldMaster);

        $restart = $this->restart();

        $this->assertProcessSucceeded($restart);
        self::assertStringContainsString(
            sprintf('Stopping the running Swoole HTTP Server (master pid %d)', $oldMaster),
            $restart->getOutput(),
        );

        self::assertNotSame($oldMaster, $this->masterPid(otherThan: $oldMaster));
        self::assertSame(
            [],
            array_values(array_filter($oldTree, new ProcessTree()->isRunning(...))),
            'Part of the old server outlived the restart.',
        );

        $this->runAsCoroutineAndWait(function (): void {
            $this->deferServerStop();

            $this->assertServerAnswers();
        });
    }

    public function testRestartLetsARequestInFlightFinish(): void
    {
        $this->markTestSkippedOnSwoole(
            'Swoole 6.3 resets the connection of a request in flight when the master is told to shut down.'
        );

        $this->startServer();
        $oldMaster = $this->masterPid();

        $this->runAsCoroutineAndWait(function (): void {
            go(static function (): void {
                $client = HttpClient::fromDomain('localhost', self::port(), false);
                self::assertTrue($client->connect(self::connectTimeout(), waitIfNoConnection: true));

                $response = $client->send(self::SLOW_ROUTE)['response'];

                self::assertSame(200, $response['statusCode'], 'The restart cut off a request in flight.');
            });

            go(function (): void {
                // Long enough for the request to have reached a worker and started blocking it.
                Coroutine::sleep(1);

                $this->assertProcessSucceeded($this->restart());
            });
        });

        self::assertNotSame($oldMaster, $this->masterPid(otherThan: $oldMaster));

        $this->runAsCoroutineAndWait(function (): void {
            $this->deferServerStop();

            $this->assertServerAnswers();
        });
    }

    public function testRestartWithNoServerRunningStartsOne(): void
    {
        $restart = $this->restart();

        $this->assertProcessSucceeded($restart);
        self::assertStringNotContainsString('Stopping the running', $restart->getOutput());

        $this->runAsCoroutineAndWait(function (): void {
            $this->deferServerStop();

            $this->assertServerAnswers();
        });
    }

    /**
     * What a broken release does to a restart: the new server cannot be configured, and the old one has
     * to go on serving as if nothing had been tried.
     */
    public function testRestartThatCannotConfigureTheNewServerLeavesTheRunningOneAlone(): void
    {
        $this->startServer();
        $oldMaster = $this->masterPid();

        $restart = $this->restart(['--port=not-a-port']);

        $this->assertProcessFailed($restart);
        self::assertStringContainsString('Port must be a number.', $restart->getErrorOutput() . $restart->getOutput());
        self::assertSame($oldMaster, $this->masterPid());

        $this->runAsCoroutineAndWait(function (): void {
            $this->deferServerStop();

            $this->assertServerAnswers();
        });
    }

    private function startServer(): void
    {
        $serverStart = $this->createConsoleProcess([
            'swoole:server:start',
            '--host=localhost',
            sprintf('--port=%d', self::port()),
        ]);

        $serverStart->setTimeout(self::coverageEnabled() ? 10 : 3);
        $serverStart->disableOutput();
        $serverStart->run();

        $this->assertProcessSucceeded($serverStart);

        $this->runAsCoroutineAndWait(function (): void {
            $this->assertServerAnswers();
        });
    }

    /**
     * @param list<string> $options replacing the port this test's server runs on
     */
    private function restart(array $options = []): Process
    {
        $restart = $this->createConsoleProcess([
            'swoole:server:restart',
            '--host=localhost',
            ...($options === [] ? [sprintf('--port=%d', self::port())] : $options),
        ]);

        $restart->setTimeout(30);
        $restart->run();

        return $restart;
    }

    /**
     * The master the pid file names, waiting for one other than $otherThan when given: the new master
     * writes the file once it is up, which can be a moment after the command that started it returned.
     */
    private function masterPid(?int $otherThan = null): int
    {
        $pidFile = $this->getVarDirectoryPath() . '/swoole.pid';
        $deadline = microtime(true) + 5.0;

        do {
            $contents = @file_get_contents($pidFile);
            $pid = is_string($contents) && ctype_digit(trim($contents)) ? (int) trim($contents) : null;

            if ($pid !== null && $pid !== $otherThan) {
                return $pid;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        self::fail(sprintf(
            'The pid file %s names %s.',
            $pidFile,
            $otherThan === null ? 'no master' : sprintf('no master but the old one, %d', $otherThan),
        ));
    }

    private function assertServerAnswers(): void
    {
        $client = HttpClient::fromDomain('localhost', self::port(), false);
        self::assertTrue($client->connect(self::connectTimeout(), waitIfNoConnection: true));
        $this->assertHelloWorldRequestSucceeded($client);
    }
}
