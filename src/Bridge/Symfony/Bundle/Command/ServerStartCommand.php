<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command;

use Override;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class ServerStartCommand extends ServerExecutionCommand
{
    use RunsServerInBackground;

    #[Override]
    protected function configure(): void
    {
        $this->setDescription('Run Swoole HTTP server in the background.');
        $this->addPidFileOption();

        parent::configure();
    }

    #[Override]
    protected function prepareServerConfiguration(
        HttpServerConfiguration $serverConfiguration,
        InputInterface $input,
    ): void {
        $this->daemonize($serverConfiguration, $input);

        parent::prepareServerConfiguration($serverConfiguration, $input);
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
