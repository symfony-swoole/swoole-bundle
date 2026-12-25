<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server;

use Assert\AssertionFailedException;
use Swoole\Http\Server;
use Swoole\Process;
use Swoole\Server\Port as Listener;
use SwooleBundle\SwooleBundle\Bridge\OpenSwoole\Metrics\MetricsProvider as OpenSwooleMetricsProvider;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Metrics\MetricsProvider as SwooleMetricsProvider;
use SwooleBundle\SwooleBundle\Server\Exception\IllegalInitializationException;
use SwooleBundle\SwooleBundle\Server\Exception\NotRunningException;
use SwooleBundle\SwooleBundle\Server\Exception\PortUnavailableException;
use SwooleBundle\SwooleBundle\Server\Exception\UnexpectedPortException;
use SwooleBundle\SwooleBundle\Server\Exception\UninitializedException;
use SwooleBundle\SwooleBundle\Server\Runtime\Watch\ProcessStopper;
use Throwable;

/**
 * @phpstan-import-type OpenSwooleServerMetricsShape from OpenSwooleMetricsProvider
 * @phpstan-import-type SwooleServerMetricsShape from SwooleMetricsProvider
 */
final class HttpServer
{
    public const int GRACEFUL_SHUTDOWN_TIMEOUT_SECONDS = 10;

    /**
     * @var Server|null
     */
    private $server;

    /**
     * @var array<Listener>
     */
    private $listeners = [];
    private $signalTerminate;
    private $signalReload;
    private $signalKill;

    public function __construct(
        private readonly HttpServerConfiguration $configuration,
        private bool $running = false,
        private readonly ProcessStopper $processStopper = new ProcessStopper(),
    ) {
        $this->signalTerminate = defined('SIGTERM') ? (int) constant('SIGTERM') : 15;
        $this->signalReload = defined('SIGUSR1') ? (int) constant('SIGUSR1') : 10;
        $this->signalKill = defined('SIGKILL') ? (int) constant('SIGKILL') : 9;
    }

    /**
     * Attach already configured Swoole HTTP Server instance.
     */
    public function attach(Server $server): void
    {
        $this->assertNotInitialized();
        $this->assertInstanceConfiguredProperly($server);

        $this->server = $server;
        $defaultSocketPort = $this->configuration->getServerSocket()
            ->port();

        foreach ($server->ports as $listener) {
            if ($listener->port === $defaultSocketPort) {
                continue;
            }

            $this->assertPortAvailable($this->listeners, $listener->port);
            $this->listeners[$listener->port] = $listener;
        }
    }

    public function start(): bool
    {
        return $this->running = $this->getServer()->start();
    }

    /**
     * @throws AssertionFailedException
     * @throws NotRunningException
     */
    public function shutdown(bool $noDelay = false): void
    {
        if ($this->server instanceof Server) {
            $this->server->shutdown();
        } elseif ($this->isRunningInBackground()) {
            if ($noDelay) {
                $this->immediateSignalShutdown($this->configuration->getPid());
            } else {
                $this->gracefulSignalShutdown($this->configuration->getPid(), self::GRACEFUL_SHUTDOWN_TIMEOUT_SECONDS);
            }
        } else {
            throw NotRunningException::make();
        }
    }

    /**
     * @throws AssertionFailedException
     * @throws NotRunningException
     */
    public function reload(): void
    {
        if ($this->server instanceof Server) {
            $this->server->reload();
        } elseif ($this->isRunningInBackground()) {
            Process::kill($this->configuration->getPid(), $this->signalReload);
        } else {
            throw NotRunningException::make();
        }
    }

    /**
     * @return OpenSwooleServerMetricsShape|SwooleServerMetricsShape
     */
    public function metrics(): array
    {
        return $this->getServer()->stats();
    }

    public function isRunning(): bool
    {
        return $this->running || $this->isRunningInBackground();
    }

    public function getServer(): Server
    {
        if ($this->server === null) {
            throw UninitializedException::make();
        }

        return $this->server;
    }

    public function dispatchTask(mixed $data): void
    {
        $this->getServer()->task($data);
    }

    /**
     * Whether the current process is a task worker (tasks cannot be created there, only in event workers).
     */
    public function isTaskWorker(): bool
    {
        return $this->server instanceof Server && $this->server->taskworker === true;
    }

    public function getRandomEventWorkerId(): int
    {
        return random_int(0, max(1, $this->configuration->getWorkerCount()) - 1);
    }

    public function sendMessageToWorker(mixed $message, int $workerId): bool
    {
        return $this->getServer()->sendMessage($message, $workerId);
    }

    /**
     * @return array<Listener>
     */
    public function getListeners(): array
    {
        return $this->listeners;
    }

    private function isRunningInBackground(): bool
    {
        try {
            return Process::kill($this->configuration->getPid(), 0);
        } catch (Throwable) {
            return false;
        }
    }

    private function assertNotInitialized(): void
    {
        if ($this->server === null) {
            return;
        }

        throw IllegalInitializationException::make();
    }

    private function assertInstanceConfiguredProperly(Server $server): void
    {
        $defaultSocket = $this->configuration->getServerSocket();

        if ($defaultSocket->port() !== $server->port) {
            throw UnexpectedPortException::with($server->port, $defaultSocket->port());
        }
    }

    /**
     * @param array<Listener> $listeners
     */
    private function assertPortAvailable(array $listeners, int $port): void
    {
        if (array_key_exists($port, $listeners) === false) {
            return;
        }

        throw PortUnavailableException::fortPort($port);
    }

    /**
     * With ext-posix, the server is the master and everything below it, and all of it is given the
     * timeout. Killing the master alone would leave its manager and workers running on Swoole, and the
     * port bound.
     *
     * @see ProcessStopper::stopPid()
     */
    private function gracefulSignalShutdown(int $masterPid, float $timeoutSeconds): void
    {
        if (function_exists('posix_kill')) {
            $this->processStopper->stopPid($masterPid, $timeoutSeconds);

            return;
        }

        Process::kill($masterPid, $this->signalTerminate);

        $start = $now = microtime(true);
        $max = $start + $timeoutSeconds;
        while ($this->isRunningInBackground() && $now < $max) {
            $now = microtime(true);
            usleep(1000);
        }

        if (!$this->isRunningInBackground()) {
            return;
        }

        Process::kill($masterPid, $this->signalKill);
    }

    /**
     * @see ProcessStopper::killPid()
     */
    private function immediateSignalShutdown(int $masterPid): void
    {
        if (function_exists('posix_kill')) {
            $this->processStopper->killPid($masterPid);

            return;
        }

        Process::kill($masterPid, $this->signalKill);
    }
}
