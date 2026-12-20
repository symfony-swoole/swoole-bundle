<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Server\Runtime\Watch\ProcessTree;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;

/**
 * swoole:server:stop --no-delay kills the server: the master and every process below it.
 *
 * SIGKILL to the master alone is not that. It cannot be handled, so the master cannot pass it on. In the
 * process running mode the manager notices and takes the workers down with it, but in the reactor mode
 * (SWOOLE_BASE) the workers are the master's own children: they are reparented to init and keep the
 * listen socket. The command reported a stop while the server went on holding its port.
 *
 * Asserted on the processes, not on the port: an orphaned tree stops answering requests too, while it
 * still holds the socket.
 */
final class SwooleServerStopNoDelayTest extends ServerTestCase
{
    /**
     * Away from the ports most tests use. The processes asserted on are found from the pid file, so a
     * stray server on the port would make the start fail rather than pass for this one.
     */
    private const int PORT_OFFSET = 3;

    /**
     * The server's processes, read while it was running, so tearDown() can take down what a failed
     * assertion left behind.
     *
     * @var list<int>
     */
    private array $tree = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
    }

    #[Override]
    protected function tearDown(): void
    {
        new ProcessTree()->kill($this->tree, 9);
        $this->tree = [];

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideRunningModes(): iterable
    {
        yield 'process' => [[]];
        yield 'reactor' => [['APP_ENV' => 'reactor']];
    }

    /**
     * @param array<string, string> $envs
     */
    #[DataProvider('provideRunningModes')]
    public function testStopWithoutDelayLeavesNothingRunning(array $envs): void
    {
        $serverStart = $this->createConsoleProcess([
            'swoole:server:start',
            '--host=localhost',
            sprintf('--port=%d', self::port(self::PORT_OFFSET)),
        ], $envs);
        $serverStart->setTimeout(10);
        $serverStart->run();
        $this->assertProcessSucceeded($serverStart);

        $this->runAsCoroutineAndWait(static function (): void {
            $client = HttpClient::fromDomain('localhost', self::port(self::PORT_OFFSET), false);

            self::assertTrue($client->connect(self::connectTimeout(20), 1, true), 'The server never came up.');
        });

        $processes = new ProcessTree();
        $this->tree = $processes->of($this->masterPid());
        self::assertGreaterThan(
            1,
            count($this->tree),
            'Only the master was found. Without a manager and workers below it there is nothing here that '
            . 'could be left running, and the test would prove nothing.',
        );

        $this->serverStop(['--no-delay'], $envs);

        $stillRunning = array_values(array_filter($this->tree, $processes->isRunning(...)));

        self::assertSame(
            [],
            $stillRunning,
            'Part of the server outlived swoole:server:stop --no-delay and still holds the listen socket: '
            . implode('; ', array_map($processes->describe(...), $stillRunning)),
        );
    }

    /**
     * The master's pid, from the pid file swoole:server:start was pointed at.
     */
    private function masterPid(): int
    {
        $pid = file_get_contents(sprintf('%s/swoole.pid', $this->getVarDirectoryPath()));
        self::assertIsString($pid, 'swoole:server:start wrote no pid file.');
        self::assertMatchesRegularExpression('/^\d+$/', trim($pid));

        return (int) trim($pid);
    }
}
