<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command;

use Assert\Assertion;
use Override;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Exception\CouldNotCreatePidFileException;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\Runtime\Watch\ProcessStopper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Replaces a daemonized server with a new one started from this command's own code.
 *
 * swoole:server:reload cannot do that. Its workers are forked from the master that is already running,
 * so they run what that master had loaded, from the directory it was started in - after a deploy that
 * switched a symlink to a new release, that is still the old release. Only a new master runs the new
 * code, and this command is that master: it is the process that boots the kernel, from wherever its
 * bin/console was run, and goes on to become the server.
 *
 * Which is also why it can refuse before anything is touched. By the time the running server is looked
 * at, this process has booted the kernel the new server will run - its container compiled, its bundles
 * configured - and resolved the server's configuration from the options given. A release that cannot do
 * that fails here, and the old server goes on serving. What cannot be tried beforehand is the swoole
 * server itself: it binds its port as it is constructed, and the port is the old server's until it is
 * gone.
 */
final class ServerRestartCommand extends ServerExecutionCommand
{
    use RunsServerInBackground;

    /**
     * Longer than swoole's own `max_wait_time` default of three seconds, for the reason
     * swoole:server:watch gives its own stop timeout: workers still finishing requests are given the time
     * the server would give them, and are not killed in the middle of it.
     */
    private const float STOP_TIMEOUT_S = 15.0;

    private float $stopTimeout = self::STOP_TIMEOUT_S;

    #[Override]
    protected function configure(): void
    {
        $this->setDescription(
            'Replace the Swoole HTTP server running in the background with a new one, started from this '
            . 'code. Unlike reload, it picks up everything, a new release included.'
        );
        $this->addPidFileOption();
        $this->addOption(
            'stop-timeout',
            null,
            InputOption::VALUE_REQUIRED,
            'Seconds the running server is given to stop before it is killed. Must be longer than its '
            . 'worker_max_wait_time.',
            (string) self::STOP_TIMEOUT_S
        );

        parent::configure();
    }

    #[Override]
    protected function prepareServerConfiguration(
        HttpServerConfiguration $serverConfiguration,
        InputInterface $input,
    ): void {
        $stopTimeout = $input->getOption('stop-timeout');
        Assertion::numeric($stopTimeout, 'Stop timeout must be a number of seconds.');
        Assertion::greaterThan((float) $stopTimeout, 0, 'Stop timeout must be longer than zero seconds.');
        $this->stopTimeout = (float) $stopTimeout;

        $this->daemonize($serverConfiguration, $input);

        parent::prepareServerConfiguration($serverConfiguration, $input);
    }

    /**
     * The last things that can be checked before the old server is stopped: that it can be stopped at
     * all - signals go out through ext-posix - and that the new one will be able to write its pid file.
     * Without that file nothing could find the new server afterwards, this command included. It may be
     * the old server's and on its way out, so it is enough that it can be written or that its directory
     * can.
     */
    #[Override]
    protected function stopRunningServer(HttpServerConfiguration $serverConfiguration, SymfonyStyle $io): bool
    {
        Assertion::true(
            function_exists('posix_kill'),
            'swoole:server:restart needs ext-posix to stop the running server; nothing has been stopped.'
        );

        $pidFile = $serverConfiguration->getPidFile();

        if (!is_writable($pidFile) && !is_writable(dirname($pidFile))) {
            throw CouldNotCreatePidFileException::forPath($pidFile);
        }

        $pid = $serverConfiguration->getPid();
        $io->comment(sprintf(
            'Stopping the running Swoole HTTP Server (master pid %d), within %.0fs.',
            $pid,
            $this->stopTimeout
        ));

        $startedAt = microtime(true);
        $killed = new ProcessStopper()->stopPid($pid, $this->stopTimeout);

        if ($killed !== []) {
            $io->warning(sprintf(
                'The running server did not stop within %.0fs, and %d of its process(es) had to be killed. '
                . 'Raise --stop-timeout above its worker_max_wait_time to let it shut down on its own.',
                $this->stopTimeout,
                count($killed),
            ));

            return true;
        }

        $io->comment(sprintf('Stopped in %.1fs.', microtime(true) - $startedAt));

        return true;
    }

    #[Override]
    protected function startServer(
        HttpServerConfiguration $serverConfiguration,
        HttpServer $server,
        SymfonyStyle $io,
    ): void {
        $this->startInBackground($serverConfiguration, $server);
    }
}
