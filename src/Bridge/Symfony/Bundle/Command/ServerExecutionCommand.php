<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\Command;

use Assert\Assertion;
use Assert\AssertionFailedException;
use Exception;
use InvalidArgumentException;
use Override;
use Swoole\Http\Server;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\TaskWorkerFailure;
use SwooleBundle\SwooleBundle\Common\System\System;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\Configurator\Configurator;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\HttpServerFactory;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException as SfInvalidArgumentException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

use function SwooleBundle\SwooleBundle\decode_string_as_set;
use function SwooleBundle\SwooleBundle\format_bytes;
use function SwooleBundle\SwooleBundle\get_max_memory;

/**
 * @phpstan-import-type RuntimeConfiguration from Bootable
 */
abstract class ServerExecutionCommand extends Command
{
    use ParametersHelper;

    private bool $testing = false;

    public function __construct(
        private readonly HttpServerFactory $httpServerFactory,
        private readonly HttpServer $server,
        private readonly HttpServerConfiguration $serverConfiguration,
        private readonly Configurator $serverConfigurator,
        protected ParameterBagInterface $parameterBag,
        private readonly Bootable $bootManager,
        private readonly ?TaskWorkerFailure $taskWorkerFailure = null,
    ) {
        parent::__construct();
    }

    public function enableTestMode(): void
    {
        $this->testing = true;
    }

    /**
     * Disables default POSIX signal handling on application assigning. Swoole doesn't support it.
     */
    #[Override]
    public function setApplication(?Application $application = null): void
    {
        if ($application === null) {
            throw new InvalidArgumentException('Application cannot be null');
        }

        $application->setSignalsToDispatchEvent();

        parent::setApplication($application);
    }

    /**
     * @throws AssertionFailedException
     * @throws SfInvalidArgumentException
     */
    protected function configure(): void
    {
        $sockets = $this->serverConfiguration->getSockets();
        $serverSocket = $sockets->getServerSocket();
        $this->addOption(
            'host',
            null,
            InputOption::VALUE_REQUIRED,
            'Host name to bind to. To bind to any host, use: 0.0.0.0',
            $serverSocket->host()
        )
            ->addOption(
                'port',
                null,
                InputOption::VALUE_REQUIRED,
                'Listen for Swoole HTTP Server on this port, when 0 random available port is chosen',
                (string) $serverSocket->port()
            )
            ->addOption(
                'serve-static',
                's',
                InputOption::VALUE_NONE,
                'Enables serving static content from public directory'
            )
            ->addOption(
                'public-dir',
                null,
                InputOption::VALUE_REQUIRED,
                'Public directory',
                $this->getDefaultPublicDir()
            )
            // VALUE_IS_ARRAY, because the default is the configured list and the code below reads
            // one. Declared as a single value these could only ever be left alone: any value passed
            // on the command line arrived as a string and aborted the command on the assertion.
            ->addOption(
                'trusted-hosts',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Trusted hosts, comma separated or repeated',
                $this->parameterBag->get('swoole.http_server.trusted_hosts')
            )
            ->addOption(
                'trusted-proxies',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Trusted proxies, comma separated or repeated; * trusts all',
                $this->parameterBag->get('swoole.http_server.trusted_proxies')
            )
            ->addOption('api', null, InputOption::VALUE_NONE, 'Enable API Server')
            ->addOption(
                'api-host',
                null,
                InputOption::VALUE_REQUIRED,
                'Host name for API Server to bind to',
                $this->parameterBag->get('swoole.http_server.api.host')
            )
            ->addOption(
                'api-port',
                null,
                InputOption::VALUE_REQUIRED,
                'Listen for API Server on this port',
                $this->parameterBag->get('swoole.http_server.api.port')
            );
    }

    /**
     * @throws AssertionFailedException
     * @throws Exception
     * @throws InvalidArgumentException
     * @throws SfInvalidArgumentException
     */
    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $this->prepareServerConfiguration($this->serverConfiguration, $input);

        if ($this->server->isRunning() && !$this->stopRunningServer($this->serverConfiguration, $io)) {
            $io->error('Swoole HTTP Server is already running');
            exit(1);
        }

        $swooleServer = $this->makeSwooleHttpServer();
        $this->serverConfigurator->configure($swooleServer);
        $this->server->attach($swooleServer);

        // TODO: Lock server configuration here
        //        $this->serverConfiguration->lock();

        $runtimeConfiguration = ['symfonyStyle' => $io] + $this->prepareRuntimeConfiguration(
            $this->serverConfiguration,
            $input
        );
        $this->bootManager->boot($runtimeConfiguration);

        $sockets = $this->serverConfiguration->getSockets();
        $serverSocket = $sockets->getServerSocket();
        $io->success(sprintf('Swoole HTTP Server started on http://%s', $serverSocket->addressPort()));
        if ($sockets->hasApiSocket()) {
            $io->success(sprintf('API Server started on http://%s', $sockets->getApiSocket()->addressPort()));
        }
        if ($sockets->hasWebSocketSocket()) {
            $io->success(sprintf(
                'WebSocket Server started on ws://%s',
                $sockets->getWebSocketSocket()->addressPort(),
            ));
        }
        $io->table(
            ['Configuration', 'Values'],
            $this->prepareConfigurationRowsToPrint($this->serverConfiguration, $runtimeConfiguration)
        );

        if ($this->testing) {
            return 0;
        }

        $this->startServer($this->serverConfiguration, $this->server, $io);

        // start() returns when the server is down, and the one thing that can have brought it down
        // rather than a signal is a task worker giving up on its commands. Saying so with the exit code
        // is what lets a supervisor tell that from a stop it asked for - see TaskWorkerFailure.
        if ($this->taskWorkerFailure?->isRaised() ?? false) {
            $io->error('Swoole HTTP Server stopped because a task worker could not run its commands.');

            return 1;
        }

        return 0;
    }

    /**
     * @throws AssertionFailedException
     */
    protected function prepareServerConfiguration(
        HttpServerConfiguration $serverConfiguration,
        InputInterface $input,
    ): void {
        $sockets = $serverConfiguration->getSockets();

        /** @var string $port */
        $port = $input->getOption('port');

        /** @var string|null $host */
        $host = $input->getOption('host');

        Assertion::numeric($port, 'Port must be a number.');
        Assertion::string($host, 'Host must be a string.');

        $newServerSocket = $sockets->getServerSocket()
            ->withPort((int) $port)
            ->withHost($host);

        $sockets->changeServerSocket($newServerSocket);

        if ((bool) $input->getOption('api') || $sockets->hasApiSocket()) {
            /** @var string|null $apiHost */
            $apiHost = $input->getOption('api-host');
            /** @var string $apiPort */
            $apiPort = $input->getOption('api-port');
            Assertion::string($apiHost, 'API host must be a string.');
            Assertion::numeric($apiPort, 'Port must be a number.');

            $sockets->changeApiSocket(new Socket($apiHost, (int) $apiPort));
        }

        if (!filter_var($input->getOption('serve-static'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $publicDir = $input->getOption('public-dir');
        Assertion::string($publicDir, 'Public dir must be a valid path');
        $serverConfiguration->enableServingStaticFiles($publicDir);
    }

    /**
     * @return RuntimeConfiguration
     * @throws AssertionFailedException
     */
    protected function prepareRuntimeConfiguration(
        HttpServerConfiguration $serverConfiguration,
        InputInterface $input,
    ): array {
        $trustedHosts = $input->getOption('trusted-hosts');
        Assertion::isArray($trustedHosts);
        Assertion::allString($trustedHosts);
        $trustedProxies = $input->getOption('trusted-proxies');
        Assertion::isArray($trustedProxies);
        Assertion::allString($trustedProxies);
        $runtimeConfiguration = [];

        if ($trustedHosts !== []) {
            $runtimeConfiguration['trustedHosts'] = $this->decodeSet($trustedHosts);
        }
        if ($trustedProxies !== []) {
            $runtimeConfiguration['trustedProxies'] = $this->decodeSet($trustedProxies);
        }

        if (
            array_key_exists('trustedProxies', $runtimeConfiguration)
            && in_array('*', $runtimeConfiguration['trustedProxies'], true)
        ) {
            $runtimeConfiguration['trustAllProxies'] = true;
            $runtimeConfiguration['trustedProxies'] = array_filter(
                $runtimeConfiguration['trustedProxies'],
                static fn(string $trustedProxy): bool => $trustedProxy !== '*'
            );
        }

        return $runtimeConfiguration;
    }

    /**
     * Rows produced by this function will be printed on server startup in table with following form:
     * | Configuration | Value |.
     *
     * @param RuntimeConfiguration $runtimeConfiguration
     * @return array<array<int|string>>
     * @throws AssertionFailedException
     */
    protected function prepareConfigurationRowsToPrint(
        HttpServerConfiguration $serverConfiguration,
        array $runtimeConfiguration,
    ): array {
        $kernelEnv = $this->parameterBag->get('kernel.environment');
        Assertion::string($kernelEnv, 'Kernel environment must be a string.');

        $rows = [
            ['extension', System::create()->extension()->toString()],
            ['env', $kernelEnv],
            ['debug', (string) var_export($this->parameterBag->get('kernel.debug'), true)],
            ['user:group', $serverConfiguration->getUser() . ':' . $serverConfiguration->getGroup()],
            ['running_mode', $serverConfiguration->getRunningMode()],
            ['coroutines', $serverConfiguration->getCoroutinesEnabled() ? 'enabled' : 'disabled'],
            ['fiber_context', $serverConfiguration->isFiberContextEnabled() ? 'enabled' : 'disabled'],
            ['worker_count', (string) $serverConfiguration->getWorkerCount()],
            ['task_worker_count', (string) $serverConfiguration->getTaskWorkerCount()],
            ['reactor_count', (string) $serverConfiguration->getReactorCount()],
            ['worker_max_request', (string) $serverConfiguration->getMaxRequest()],
            ['worker_max_request_grace', (string) $serverConfiguration->getMaxRequestGrace()],
            ['memory_limit', format_bytes(get_max_memory())],
            ['trusted_hosts', implode(', ', $runtimeConfiguration['trustedHosts'] ?? [])],
        ];

        if (isset($runtimeConfiguration['trustAllProxies'])) {
            $rows[] = ['trusted_proxies', '*'];
        } else {
            $rows[] = ['trusted_proxies', implode(', ', $runtimeConfiguration['trustedProxies'] ?? [])];
        }

        if ($this->serverConfiguration->hasPublicDir()) {
            $rows[] = ['public_dir', $serverConfiguration->getPublicDir()];
        }
        if ($this->serverConfiguration->hasHttpCompression()) {
            $rows[] = ['http_compression', 'enabled'];
            $rows[] = ['http_compression_level', $serverConfiguration->getHttpCompressionLevel()];
        }

        if ($this->serverConfiguration->hasPublicDir()) {
            $rows[] = ['upload_tmp_dir', $serverConfiguration->getUploadTmpDir()];
        }

        return $rows;
    }

    /**
     * Whether a server that is already running - the configured pid file names a live process - has been
     * stopped to make way for this one. By default it is left alone, and the command refuses to start
     * rather than fight it for the port.
     *
     * Called once this command's configuration has been resolved, and before anything of the new server
     * exists: the swoole server binds its port as it is constructed, so the old one has to be gone first.
     */
    protected function stopRunningServer(HttpServerConfiguration $serverConfiguration, SymfonyStyle $io): bool
    {
        return false;
    }

    protected function startServer(
        HttpServerConfiguration $serverConfiguration,
        HttpServer $server,
        SymfonyStyle $io,
    ): void {
        $io->comment('Quit the server with CONTROL-C.');

        if ($server->start()) {
            $io->newLine();
            $io->success('Swoole HTTP Server has been successfully shutdown.');
        } else {
            $io->error('Failure during starting Swoole HTTP Server.');
        }
    }

    /**
     * @throws AssertionFailedException
     */
    private function getDefaultPublicDir(): string
    {
        return $this->serverConfiguration->hasPublicDir() ? $this->serverConfiguration->getPublicDir() :
            $this->getProjectDirectory() . '/public';
    }

    private function makeSwooleHttpServer(): Server
    {
        $sockets = $this->serverConfiguration->getSockets();
        $serverSocket = $sockets->getServerSocket();

        return $this->httpServerFactory->make(
            $serverSocket,
            $this->serverConfiguration->getRunningMode(),
            ...$sockets->getListenerSockets()
        );
    }

    /**
     * Flattens what the option holds into one list of entries.
     *
     * Every element is decoded rather than only a lone one, so that the three shapes the option can
     * arrive in all mean the same thing: one comma separated value, the option repeated, or the two
     * mixed. The single element case is also what the configured default looks like once an env
     * placeholder has been resolved - `%env(TRUSTED_HOSTS)%` is normalized while it is still a
     * placeholder, so the whole list arrives as one string inside a one element array.
     *
     * @param array<string> $set
     * @return array<string>
     */
    private function decodeSet(array $set): array
    {
        if ($set === []) {
            return [];
        }

        return array_merge(...array_map(
            static fn(string $value): array => decode_string_as_set($value),
            $set,
        ));
    }
}
