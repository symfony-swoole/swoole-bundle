<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Server\Runtime\Watch;

use Override;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Server\Runtime\Watch\ServerProcess;

final class ServerProcessTest extends TestCase
{
    private const float WAIT_TIMEOUT_S = 5.0;

    /**
     * @var resource|null
     */
    private $output;

    #[Override]
    protected function setUp(): void
    {
        // appended to, as a terminal or a pipe is, rather than written at an offset each process keeps for itself
        $path = tempnam(sys_get_temp_dir(), 'server_process_');
        self::assertIsString($path);
        $output = fopen($path, 'a+');
        self::assertIsResource($output);
        unlink($path);
        $this->output = $output;
    }

    #[Override]
    protected function tearDown(): void
    {
        // phpcs:ignore SlevomatCodingStandard.Variables.DisallowSuperGlobalVariable
        unset($_ENV['SERVER_PROCESS_TEST_FROM_DOTENV']);

        if ($this->output === null) {
            return;
        }

        fclose($this->output);
        $this->output = null;
    }

    /**
     * Nothing in between: the child is given the stream itself, so what it prints is in the file without
     * anybody having read it.
     */
    public function testTheProcessWritesStraightToTheStreamsItIsGiven(): void
    {
        $process = $this->start('fwrite(STDOUT, "out\n"); fwrite(STDERR, "err\n");');

        $this->awaitEnd($process);

        self::assertSame("out\nerr\n", $this->written());
    }

    /**
     * The environment Process gives a child: this one's, what Dotenv put into $_ENV, and what is set for it.
     */
    public function testTheEnvironmentIsTheOneProcessWouldGive(): void
    {
        // phpcs:ignore SlevomatCodingStandard.Variables.DisallowSuperGlobalVariable
        $_ENV['SERVER_PROCESS_TEST_FROM_DOTENV'] = 'from dotenv';
        $process = $this->start(
            'echo getenv("SERVER_PROCESS_TEST_FROM_DOTENV"), "|", getenv("APP_ENV"), "|", getenv("PATH") !== false;',
            ['APP_ENV' => 'set for it'],
        );

        $this->awaitEnd($process);

        self::assertSame('from dotenv|set for it|1', $this->written());
    }

    public function testAProcessThatEndedHasNoPid(): void
    {
        $process = $this->start('');

        $this->awaitEnd($process);

        self::assertNull($process->getPid());
    }

    public function testAProcessThatStopsWhenAskedIsNotWaitedForAnyLonger(): void
    {
        $process = $this->start('sleep(10);');
        self::assertIsInt($process->getPid());

        $startedAt = microtime(true);
        $process->stop(self::WAIT_TIMEOUT_S);

        self::assertFalse($process->isRunning());
        self::assertLessThan(self::WAIT_TIMEOUT_S, microtime(true) - $startedAt);
    }

    public function testAProcessIgnoringTheRequestIsKilledOnceTheTimeoutIsUp(): void
    {
        if (!function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-pcntl is required for the child to ignore SIGTERM.');
        }

        $process = $this->start('pcntl_signal(SIGTERM, SIG_IGN); echo "ignoring\n"; sleep(10);');
        $this->awaitWritten("ignoring\n");

        $startedAt = microtime(true);
        $process->stop(0.3);

        self::assertFalse($process->isRunning());
        self::assertGreaterThanOrEqual(0.3, microtime(true) - $startedAt);
        self::assertLessThan(self::WAIT_TIMEOUT_S, microtime(true) - $startedAt);
    }

    /**
     * @param array<string, string> $environment
     */
    private function start(string $code, array $environment = []): ServerProcess
    {
        self::assertIsResource($this->output);

        return ServerProcess::start(
            [PHP_BINARY, '-r', $code],
            sys_get_temp_dir(),
            $environment,
            $this->output,
            $this->output,
        );
    }

    private function awaitEnd(ServerProcess $process): void
    {
        $deadline = microtime(true) + self::WAIT_TIMEOUT_S;

        while ($process->isRunning()) {
            self::assertLessThan($deadline, microtime(true), 'The process did not end.');
            usleep(10_000);
        }
    }

    private function awaitWritten(string $expected): void
    {
        $deadline = microtime(true) + self::WAIT_TIMEOUT_S;

        while ($this->written() !== $expected) {
            self::assertLessThan($deadline, microtime(true), 'The process did not write what was expected.');
            usleep(10_000);
        }
    }

    private function written(): string
    {
        self::assertIsResource($this->output);
        rewind($this->output);

        return (string) stream_get_contents($this->output);
    }
}
