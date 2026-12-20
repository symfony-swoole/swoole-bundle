<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Exception\CouldNotCreatePidFileException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Exception\PidFileNotAccessibleException;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * What swoole:server:start and swoole:server:restart share: a daemonized server, and the pid file that
 * stop, reload and the next restart find it by.
 */
trait RunsServerInBackground
{
    private function addPidFileOption(): void
    {
        $this->addOption(
            'pid-file',
            null,
            InputOption::VALUE_REQUIRED,
            'Pid file',
            $this->getProjectDirectory() . '/var/swoole.pid'
        );
    }

    private function daemonize(HttpServerConfiguration $serverConfiguration, InputInterface $input): void
    {
        /** @var string|null $pidFile */
        $pidFile = $input->getOption('pid-file');
        $serverConfiguration->daemonize($pidFile);
    }

    /**
     * Without a pid file the server could not be found afterwards, so it is not started without one.
     */
    private function startInBackground(HttpServerConfiguration $serverConfiguration, HttpServer $server): void
    {
        $pidFile = $serverConfiguration->getPidFile();

        if (!touch($pidFile)) {
            throw PidFileNotAccessibleException::forFile($pidFile);
        }

        if (!is_writable($pidFile)) {
            throw CouldNotCreatePidFileException::forPath($pidFile);
        }

        $server->start();
    }
}
