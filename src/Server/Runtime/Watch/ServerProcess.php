<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\Runtime\Watch;

use Assert\Assertion;

/**
 * The server a supervisor runs, writing straight to the streams it is given.
 *
 * Symfony's Process reads what its child prints through pipes of its own, and passing that on made the
 * supervisor a relay between the server and wherever its output was going. A relay slower than the server:
 * it read only between its sleeps and never while it walked the watched directories, and a pipe holds
 * 64 KiB. A server logging at debug level fills that in a moment, and from then on each of its writes waited
 * for the relay to come round again - a single log line taking a hundred milliseconds, and a request
 * waiting seconds for a logger. Process also keeps everything it reads, for getOutput(), so the relay grew a
 * temporary file by the whole of the server's output for as long as it ran.
 *
 * Given the supervisor's own streams instead, the server writes to them as it would started from a shell, and
 * nothing stands in between. Everything else is kept as Process does it: the environment the child gets, and
 * stopping - asked first, killed once the timeout is up.
 */
final class ServerProcess
{
    private const int SIGNAL_KILL = 9;

    private const int SIGNAL_TERMINATE = 15;

    private const int POLL_US = 10_000;

    /**
     * Process leaves these out of the environment it passes on, and so does this.
     */
    private const array NOT_PASSED_ON = ['argc', 'argv', 'ARGC', 'ARGV'];

    /**
     * Null once the process has ended and been reaped.
     *
     * @var resource|null
     */
    private $process;

    /**
     * @param resource $process
     */
    private function __construct(
        $process,
        private readonly int $pid,
    ) {
        $this->process = $process;
    }

    /**
     * Stops what is still running: a server nobody holds on to any more must not be left behind.
     */
    public function __destruct()
    {
        $this->stop(0);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment set on top of the one this process has
     * @param resource $stdout
     * @param resource $stderr
     */
    public static function start(array $command, string $workingDirectory, array $environment, $stdout, $stderr): self
    {
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => $stdout, 2 => $stderr],
            $pipes,
            $workingDirectory,
            self::environment($environment),
        );
        Assertion::isResource($process, sprintf('Could not start "%s".', implode(' ', $command)));

        return new self($process, proc_get_status($process)['pid']);
    }

    /**
     * As Process has it: null once the process is no longer running.
     */
    public function getPid(): ?int
    {
        return $this->isRunning() ? $this->pid : null;
    }

    public function isRunning(): bool
    {
        if ($this->process === null) {
            return false;
        }

        if (proc_get_status($this->process)['running']) {
            return true;
        }

        proc_close($this->process);
        $this->process = null;

        return false;
    }

    /**
     * Asks the process to stop, and kills it if it has not within the timeout.
     *
     * @param float $timeout seconds the process is given before it is killed
     */
    public function stop(float $timeout): void
    {
        if (!$this->isRunning()) {
            return;
        }

        $this->signal(self::SIGNAL_TERMINATE);
        $deadline = microtime(true) + $timeout;
        $killed = false;

        while ($this->isRunning()) {
            if (!$killed && microtime(true) >= $deadline) {
                $this->signal(self::SIGNAL_KILL);
                $killed = true;
            }

            usleep(self::POLL_US);
        }
    }

    private function signal(int $signal): void
    {
        if ($this->process === null) {
            return;
        }

        proc_terminate($this->process, $signal);
    }

    /**
     * The environment Process gives a child: this process's own - as far as $_SERVER still knows of it - with
     * what Dotenv loaded into $_ENV on top, and the variables given on top of that.
     *
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private static function environment(array $overrides): array
    {
        $inherited = getenv();
        // phpcs:ignore SlevomatCodingStandard.Variables.DisallowSuperGlobalVariable
        $inherited = array_intersect_key($inherited, $_SERVER) ?: $inherited;
        $environment = [];

        // phpcs:ignore SlevomatCodingStandard.Variables.DisallowSuperGlobalVariable
        foreach ([...$inherited, ...$_ENV, ...$overrides] as $name => $value) {
            // false is how a variable is taken out of what is passed on, as with Process
            if (
                !is_string($name)
                || $value === false
                || !is_scalar($value)
                || in_array($name, self::NOT_PASSED_ON, true)
            ) {
                continue;
            }

            $environment[$name] = (string) $value;
        }

        return $environment;
    }
}
