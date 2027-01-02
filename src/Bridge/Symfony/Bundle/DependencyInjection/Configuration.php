<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection;

use InvalidArgumentException;
use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Server\Configurator\WithHealthProcess;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;

use function SwooleBundle\SwooleBundle\decode_string_as_set;

final readonly class Configuration implements ConfigurationInterface
{
    public const string DEFAULT_PUBLIC_DIR = '%kernel.project_dir%/public';

    private const string CONFIG_NAME = 'swoole';

    public function __construct(private TreeBuilder $builder) {}

    /**
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $this->builder->getRootNode()
            ->children()
                ->arrayNode('http_server')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('host')
                            ->cannotBeEmpty()
                            ->defaultValue('0.0.0.0')
                        ->end()
                        ->scalarNode('port')
                            ->cannotBeEmpty()
                            ->defaultValue(9501)
                        ->end()
                        ->variableNode('trusted_hosts')
                            ->defaultValue([])
                            ->beforeNormalization()
                                ->ifString()
                                ->then(static fn($v): array => decode_string_as_set($v))
                            ->end()
                        ->end()
                        ->variableNode('trusted_proxies')
                            ->defaultValue([])
                            ->beforeNormalization()
                                ->ifString()
                                ->then(static fn($v): array => decode_string_as_set($v))
                            ->end()
                        ->end()
                        ->enumNode('running_mode')
                            ->cannotBeEmpty()
                            ->defaultValue('process')
                            ->values(
                                array_keys(SystemSwooleFactory::newFactoryInstance()->newInstance()->getRunningModes()),
                            )
                        ->end()
                        ->enumNode('socket_type')
                            ->cannotBeEmpty()
                            ->defaultValue('tcp')
                            ->values(['tcp', 'tcp_ipv6', 'udp', 'udp_ipv6', 'unix_dgram', 'unix_stream'])
                        ->end()
                        ->booleanNode('ssl_enabled')
                            ->defaultFalse()
                            ->treatNullLike(false)
                        ->end()
                        ->arrayNode('hmr')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->enumNode('enabled')
                                    ->cannotBeEmpty()
                                    ->defaultValue('auto')
                                    ->treatFalseLike('off')
                                    ->values(['off', 'auto', 'inotify', 'stat', 'external'])
                                ->end()
                                ->scalarNode('file_path')
                                    ->defaultValue('%swoole_bundle.cache_dir%')
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('api')
                            ->addDefaultsIfNotSet()
                            ->beforeNormalization()
                                ->ifTrue(
                                    static fn($v): bool => is_string($v) || is_bool($v) || is_numeric($v) || $v === null
                                )
                                ->then(static fn($v): array => [
                                    'enabled' => (bool) $v,
                                    'host' => '0.0.0.0',
                                    'port' => 9200,
                                ])
                            ->end()
                            ->children()
                                ->booleanNode('enabled')
                                    ->defaultFalse()
                                ->end()
                                ->scalarNode('host')
                                    ->cannotBeEmpty()
                                    ->defaultValue('0.0.0.0')
                                ->end()
                                ->scalarNode('port')
                                    ->cannotBeEmpty()
                                    ->defaultValue(9200)
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('healthcheck')
                            ->info(
                                'Liveness endpoint served by a dedicated process, '
                                . 'unaffected by worker pool saturation.'
                            )
                            ->addDefaultsIfNotSet()
                            ->beforeNormalization()
                                ->ifTrue(
                                    static fn($v): bool => is_string($v) || is_bool($v) || is_numeric($v) || $v === null
                                )
                                ->then(static fn($v): array => [
                                    'enabled' => (bool) $v,
                                    'host' => '0.0.0.0',
                                    'port' => 9300,
                                    'path' => WithHealthProcess::DEFAULT_PATH,
                                ])
                            ->end()
                            ->children()
                                ->booleanNode('enabled')
                                    ->defaultFalse()
                                ->end()
                                ->scalarNode('host')
                                    ->cannotBeEmpty()
                                    ->defaultValue('0.0.0.0')
                                ->end()
                                ->scalarNode('port')
                                    ->cannotBeEmpty()
                                    ->defaultValue(9300)
                                ->end()
                                ->scalarNode('path')
                                    ->cannotBeEmpty()
                                    ->defaultValue(WithHealthProcess::DEFAULT_PATH)
                                    ->validate()
                                        ->ifTrue(static fn($v): bool => !str_starts_with((string) $v, '/'))
                                        ->thenInvalid('Health path must start with a slash, got %s.')
                                    ->end()
                                ->end()
                                ->arrayNode('checks')
                                    ->info(
                                        'Scheduling of the health checks registered by the project. '
                                        . 'Ignored when none is registered.'
                                    )
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->integerNode('interval')
                                            ->info('Seconds between two passes over every registered check.')
                                            ->min(1)
                                            ->defaultValue(5)
                                        ->end()
                                        ->integerNode('staleness_threshold')
                                            ->info(
                                                'Seconds after which a verdict no longer counts as current '
                                                . 'and the endpoint reports unhealthy.'
                                            )
                                            ->min(1)
                                            ->defaultValue(15)
                                        ->end()
                                    ->end()
                                    ->validate()
                                        ->ifTrue(
                                            static fn(array $v): bool => $v['staleness_threshold'] < $v['interval']
                                        )
                                        ->thenInvalid(
                                            'A staleness_threshold below the interval leaves the health endpoint '
                                            . 'permanently stale, got %s.'
                                        )
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('websocket')
                            ->info(
                                'WebSocket connections on a port of their own, handled by services of the '
                                . 'application, a handler per path. The handshake goes through the kernel.'
                            )
                            ->addDefaultsIfNotSet()
                            ->canBeEnabled()
                            ->children()
                                ->scalarNode('host')
                                    ->cannotBeEmpty()
                                    ->defaultValue('0.0.0.0')
                                ->end()
                                ->scalarNode('port')
                                    ->info('Never the port of the HTTP server, the API server or the healthcheck.')
                                    ->cannotBeEmpty()
                                    ->defaultValue(9502)
                                ->end()
                                ->arrayNode('handlers')
                                    ->info(
                                        'Path => id of a service implementing WebSocketHandler. A handler with '
                                        . 'the #[AsWebSocketHandler] attribute needs no entry here.'
                                    )
                                    ->useAttributeAsKey('path')
                                    ->normalizeKeys(false)
                                    ->arrayPrototype()
                                        ->beforeNormalization()
                                            ->ifString()
                                            ->then(static fn(string $service): array => ['service' => $service])
                                        ->end()
                                        ->children()
                                            ->scalarNode('service')
                                                ->isRequired()
                                                ->cannotBeEmpty()
                                            ->end()
                                            ->booleanNode('concurrent')
                                                ->info(
                                                    'Lets the messages of one connection be handled side by side '
                                                    . 'instead of one after another.'
                                                )
                                                ->defaultFalse()
                                            ->end()
                                        ->end()
                                    ->end()
                                    ->validate()
                                        ->ifTrue(static function (array $handlers): bool {
                                            foreach (array_keys($handlers) as $path) {
                                                if (!self::isWebSocketPath($path)) {
                                                    return true;
                                                }
                                            }

                                            return false;
                                        })
                                        ->thenInvalid(
                                            'A WebSocket handler path starts with a slash and has neither a '
                                            . 'query string nor a placeholder, got %s.'
                                        )
                                    ->end()
                                ->end()
                                ->arrayNode('settings')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->integerNode('max_frame_size')
                                            ->info('Bytes. A longer message closes the connection with 1009.')
                                            ->min(1)
                                            ->defaultValue(262_144)
                                        ->end()
                                        ->integerNode('ping_interval')
                                            ->info('Seconds between the pings the server sends; 0 sends none.')
                                            ->min(0)
                                            ->defaultValue(25)
                                        ->end()
                                        ->integerNode('idle_timeout')
                                            ->info(
                                                'Seconds without a frame from the client - a pong counts - before '
                                                . 'the server closes the connection with 1001; 0 never does.'
                                            )
                                            ->min(0)
                                            ->defaultValue(60)
                                        ->end()
                                        ->arrayNode('subprotocols')
                                            ->info('Offered at the handshake, in order of preference.')
                                            ->scalarPrototype()
                                                ->cannotBeEmpty()
                                            ->end()
                                        ->end()
                                        ->integerNode('buffer_high_watermark')
                                            ->info('Bytes queued for a connection from which push() answers false.')
                                            ->min(1)
                                            ->defaultValue(1_048_576)
                                        ->end()
                                        ->integerNode('buffer_low_watermark')
                                            ->info('Bytes queued down to which it drains before onWritable().')
                                            ->min(0)
                                            ->defaultValue(65_536)
                                        ->end()
                                        ->integerNode('max_connections')
                                            ->info(
                                                'Open WebSocket connections the server keeps track of, in memory '
                                                . 'allocated at start. A handshake over it is answered 503.'
                                            )
                                            ->min(1)
                                            ->defaultValue(10_000)
                                        ->end()
                                        ->integerNode('max_pending_messages')
                                            ->info(
                                                'Messages of one connection that may wait for its handler to '
                                                . 'return. One more closes the connection with 1013.'
                                            )
                                            ->min(1)
                                            ->defaultValue(1024)
                                        ->end()
                                    ->end()
                                    ->validate()
                                        ->ifTrue(
                                            static fn(array $v): bool
                                                => $v['buffer_low_watermark'] >= $v['buffer_high_watermark']
                                        )
                                        ->thenInvalid(
                                            'buffer_low_watermark must be below buffer_high_watermark, got %s.'
                                        )
                                    ->end()
                                ->end()
                            ->end()
                        ->end() // end websocket
                        ->arrayNode('static')
                            ->addDefaultsIfNotSet()
                            ->beforeNormalization()
                                ->ifString()
                                ->then(static fn($v): array => [
                                    'mime_types' => [],
                                    'public_dir' => $v === 'off' ? null : self::DEFAULT_PUBLIC_DIR,
                                    'strategy' => $v,
                                ])
                            ->end()
                            ->children()
                                ->enumNode('strategy')
                                    ->defaultValue('auto')
                                    ->treatFalseLike('off')
                                    ->values(['off', 'default', 'advanced', 'auto'])
                                ->end()
                                ->scalarNode('public_dir')
                                    ->defaultValue(self::DEFAULT_PUBLIC_DIR)
                                ->end()
                                ->variableNode('mime_types')
                                    ->info('File extensions to mime types map.')
                                    ->defaultValue([])
                                    ->validate()
                                        ->always(static function ($mimeTypes) {
                                            $validValues = [];

                                            foreach ((array) $mimeTypes as $extension => $mimeType) {
                                                $extension = trim((string) $extension);
                                                $mimeType = trim((string) $mimeType);

                                                if ($extension === '' || $mimeType === '') {
                                                    throw new InvalidTypeException(
                                                        sprintf(
                                                            'Invalid mime type %s for file extension %s.',
                                                            $mimeType,
                                                            $extension
                                                        )
                                                    );
                                                }

                                                $validValues[$extension] = $mimeType;
                                            }

                                            return $validValues;
                                        })
                                    ->end()
                                ->end() // end mime types
                            ->end()
                        ->end() // end static
                        ->arrayNode('exception_handler')
                            ->addDefaultsIfNotSet()
                            ->beforeNormalization()
                                ->ifString()
                                ->then(static fn($v): array => [
                                    'handler_id' => null,
                                    'type' => $v,
                                    'verbosity' => 'auto',
                                ])
                            ->end()
                            ->children()
                                ->enumNode('type')
                                    ->cannotBeEmpty()
                                    ->defaultValue('auto')
                                    ->treatFalseLike('auto')
                                    ->values(['json', 'production', 'symfony', 'custom', 'auto'])
                                ->end()
                                ->enumNode('verbosity')
                                    ->cannotBeEmpty()
                                    ->defaultValue('auto')
                                    ->treatFalseLike('auto')
                                    ->values(['trace', 'verbose', 'default', 'auto'])
                                ->end()
                                ->scalarNode('handler_id')
                                    ->defaultNull()
                                ->end()
                            ->end()
                        ->end() // end exception_handler
                        ->arrayNode('services')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('debug_handler')
                                    ->defaultNull()
                                    ->setDeprecated(
                                        'k911/swoole-bundle',
                                        '0.11',
                                        'The "%node%" option is deprecated. '
                                        . 'It is no longer needed to provide debug http kernel.'
                                    )
                                ->end()
                                ->booleanNode('trust_all_proxies_handler')
                                    ->defaultFalse()
                                    ->treatNullLike(false)
                                ->end()
                                ->booleanNode('cloudfront_proto_header_handler')
                                    ->defaultFalse()
                                    ->treatNullLike(false)
                                ->end()
                                ->booleanNode('blackfire_profiler')
                                    ->defaultFalse()
                                    ->treatNullLike(false)
                                ->end()
                                ->booleanNode('blackfire_monitoring')
                                    ->defaultFalse()
                                    ->treatNullLike(false)
                                ->end()
                                ->arrayNode('tideways_apm')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')
                                            ->defaultFalse()
                                            ->treatNullLike(false)
                                        ->end()
                                        ->scalarNode('service_name')
                                            ->defaultValue('web')
                                            ->treatNullLike('web')
                                            ->validate()
                                                ->always(static fn(string $serviceName): string => trim($serviceName))
                                            ->end()
                                        ->end()
                                    ->end()
                                ->end()
                                ->arrayNode('access_log')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')
                                            ->defaultFalse()
                                            ->treatNullLike(false)
                                        ->end()
                                        ->scalarNode('format')
                                            ->defaultNull()
                                        ->end()
                                        ->scalarNode('register_monolog_formatter_service')
                                            ->defaultNull()
                                            ->treatNullLike(false)
                                        ->end()
                                        ->scalarNode('monolog_formatter_service_name')
                                            ->defaultNull()
                                        ->end()
                                        ->scalarNode('monolog_formatter_format')
                                            ->defaultNull()
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end() // drivers
                        ->arrayNode('settings')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('log_file')
                                    // TODO: NEXT MAJOR - remove default value
                                    ->defaultValue('%kernel.logs_dir%/swoole_%kernel.environment%.log')
                                ->end()
                                ->enumNode('log_level')
                                    ->cannotBeEmpty()
                                    ->values(['auto', 'debug', 'trace', 'info', 'notice', 'warning', 'error'])
                                    ->defaultValue('auto')
                                ->end()
                                ->scalarNode('pid_file')
                                    ->defaultNull()
                                ->end()
                                ->scalarNode('buffer_output_size')
                                    ->defaultValue(2_097_152)
                                ->end()
                                ->scalarNode('package_max_length')
                                    ->defaultValue(8_388_608)
                                ->end()
                                ->scalarNode('worker_count')
                                    ->defaultValue(1)
                                ->end()
                                ->scalarNode('reactor_count')
                                    ->defaultValue(1)
                                ->end()
                                ->scalarNode('worker_max_request')
                                    ->defaultValue(0)
                                ->end()
                                ->scalarNode('worker_max_request_grace')
                                    ->defaultNull()
                                ->end()
                                // Seconds a worker is given to finish what it is doing when it is told
                                // to exit, before swoole force-terminates it. Left unset, swoole's own
                                // default of 3 applies - which a worker with outstanding hooked file
                                // I/O can overrun, and then it dies mid-shutdown.
                                ->scalarNode('worker_max_wait_time')
                                    ->defaultNull()
                                ->end()
                                ->enumNode('dispatch_mode')
                                    ->values([null, 'round_robin', 'fixed', 'preemptive', 'ip', 'uid'])
                                    ->defaultNull()
                                ->end()
                                ->scalarNode('upload_tmp_dir')
                                    ->defaultValue('/tmp')
                                ->end()
                                ->scalarNode('user')
                                ->end()
                                ->scalarNode('group')
                                ->end()
                                ->booleanNode('http_compression')
                                    ->defaultFalse()
                                    ->treatNullLike(false)
                                ->end()
                                ->scalarNode('http_compression_level')
                                    ->defaultValue(4)
                                ->end()
                            ->end()
                        ->end() // settings
                    ->end()
                ->end() // server
                ->arrayNode('task_worker')
                    ->children()
                        ->arrayNode('services')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('reset_handler')
                                    ->defaultTrue()
                                    ->treatNullLike(false)
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('settings')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('worker_count')
                                    ->defaultNull()
                                ->end()
                            ->end()
                        ->end()
                        // EXPERIMENTAL - see docs/swoole-task-worker-commands.md
                        ->arrayNode('commands')
                            ->info(
                                'EXPERIMENTAL. Long running console commands to run inside task worker '
                                . 'processes. Each entry is one task worker. An entry may be a single '
                                . 'command line, or a list of command lines to run side by side in that '
                                . 'one worker - which requires platform.coroutines.enabled.'
                            )
                            ->arrayPrototype()
                                ->beforeNormalization()
                                    ->ifString()
                                    ->then(static fn(string $commandLine): array => [$commandLine])
                                ->end()
                                ->scalarPrototype()
                                    ->cannotBeEmpty()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end() // task_worker
                ->arrayNode('platform')
                    ->children()
                        ->arrayNode('logging')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('worker_context')
                                    ->info(
                                        'Adds worker, cid and command to the extra of every monolog '
                                        . 'record, so a line of a log every worker and every coroutine '
                                        . 'writes to says which of them wrote it. Off by default, '
                                        . 'because it changes what every log line looks like.'
                                    )
                                    ->defaultFalse()
                                    ->treatNullLike(false)
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('fiber_context')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->enumNode('enabled')
                                    ->cannotBeEmpty()
                                    ->defaultValue('auto')
                                    ->treatFalseLike('off')
                                    ->values(['auto', 'off', 'on'])
                                ->end()
                            ->end()
                        ->end()
                        // EXPERIMENTAL - see docs/swoole-xdebug.md
                        ->arrayNode('xdebug')
                            ->info(
                                'EXPERIMENTAL. Opens step-debugging sessions from PHP, which is the '
                                . 'only way to debug a swoole server: xdebug decides once per worker '
                                . 'process, at fork time, so its own start_with_request and the '
                                . 'XDEBUG_SESSION cookie it looks for can never see a request.'
                            )
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')
                                    ->info(
                                        'Registers the attach handlers. They cost one function_exists '
                                        . 'call where the extension is not loaded, and are guarded at '
                                        . 'runtime rather than at compile time on purpose - a '
                                        . 'container compiled without xdebug is reused by a process '
                                        . 'that has it, which is what switching the debugger on by '
                                        . 'recreating a container does.'
                                    )
                                    ->defaultTrue()
                                    ->treatNullLike(false)
                                ->end()
                                ->enumNode('requests')
                                    ->info(
                                        'When an http request attaches its worker. trigger: only when '
                                        . 'the request carries XDEBUG_SESSION or XDEBUG_TRIGGER as a '
                                        . 'cookie or query parameter, which is what a browser '
                                        . 'debugging extension sets.'
                                    )
                                    ->cannotBeEmpty()
                                    ->defaultValue('trigger')
                                    ->values(['off', 'trigger', 'always'])
                                ->end()
                                ->booleanNode('workers')
                                    ->info(
                                        'Attach every worker, http and task alike, as it starts. The '
                                        . 'only way to reach code that no request runs - message '
                                        . 'handlers, projections, long running commands, boot itself. '
                                        . 'Unconditional, so each worker pays a connection attempt.'
                                    )
                                    ->defaultFalse()
                                    ->treatNullLike(false)
                                ->end()
                                ->booleanNode('tasks')
                                    ->info(
                                        'Attach a task worker when a task arrives. Reaches message '
                                        . 'handlers running over the task transport, and unlike '
                                        . 'workers costs nothing while the queue is empty.'
                                    )
                                    ->defaultFalse()
                                    ->treatNullLike(false)
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('coroutines')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')
                                    ->defaultFalse()
                                ->end()
                                ->scalarNode('max_coroutines')
                                    ->defaultValue(100000) // swoole default
                                    ->validate()
                                        ->always(static function (?int $max): ?int {
                                            if ($max === null) {
                                                return $max;
                                            }

                                            if ($max < 1 || $max > 100000) {
                                                throw new InvalidConfigurationException(
                                                    sprintf('Max coroutines %d should be between 1 and 100000.', $max)
                                                );
                                            }

                                            return $max;
                                        })
                                    ->end()
                                ->end()
                                    ->scalarNode('max_concurrency')
                                    ->defaultNull()
                                    ->validate()
                                        ->always(static function (?int $max): ?int {
                                            if ($max === null) {
                                                return $max;
                                            }

                                            if ($max < 1 || $max > 100000) {
                                                throw new InvalidConfigurationException(
                                                    sprintf('Max concurrency %d should be between 1 and 100000.', $max)
                                                );
                                            }

                                            return $max;
                                        })
                                    ->end()
                                ->end()
                                ->scalarNode('max_queued_requests')
                                    ->info(
                                        'How many requests of a worker may wait for a turn while max_concurrency of'
                                        . ' them run; one over that is answered 503 at once. Null means as many as'
                                        . ' max_concurrency. Each waiting request holds its memory.'
                                    )
                                    ->defaultNull()
                                    ->validate()
                                        ->always(static function (?int $max): ?int {
                                            if ($max === null) {
                                                return $max;
                                            }

                                            if ($max < 0 || $max > 100000) {
                                                throw new InvalidConfigurationException(
                                                    sprintf(
                                                        'Max queued requests %d should be between 0 and 100000.',
                                                        $max
                                                    )
                                                );
                                            }

                                            return $max;
                                        })
                                    ->end()
                                ->end()
                                ->scalarNode('max_service_instances')
                                    ->defaultNull()
                                    ->validate()
                                    ->always(static function (?int $max): ?int {
                                        if ($max === null) {
                                            return $max;
                                        }

                                        if ($max < 1 || $max > 100000) {
                                            throw new InvalidConfigurationException(
                                                sprintf(
                                                    'Max service instances (%d) should be between 1 and 100000.',
                                                    $max
                                                )
                                            );
                                        }

                                        return $max;
                                    })
                                    ->end()
                                ->end()
                                ->scalarNode('max_idle_service_instances')
                                    ->defaultNull()
                                    ->validate()
                                    ->always(static function (?int $max): ?int {
                                        if ($max === null) {
                                            return $max;
                                        }

                                        if ($max < 0 || $max > 100000) {
                                            throw new InvalidConfigurationException(
                                                sprintf(
                                                    'Max idle service instances (%d) should be between 0 and 100000.',
                                                    $max
                                                )
                                            );
                                        }

                                        return $max;
                                    })
                                    ->end()
                                ->end()
                                ->arrayNode('stateful_services')
                                    ->scalarPrototype()
                                    ->beforeNormalization()
                                        ->ifString()
                                            ->then(static fn(string $v): string => trim($v))
                                        ->end()
                                    ->end()
                                ->end()
                                ->arrayNode('compile_processors')
                                    ->arrayPrototype()
                                        ->beforeNormalization()
                                            ->ifString()
                                                ->then(static fn(string $v): array => ['class' => $v])
                                            ->end()
                                        ->children()
                                            ->scalarNode('class')
                                                ->cannotBeEmpty()
                                            ->end()
                                            ->integerNode('priority')
                                                ->defaultValue(0)
                                            ->end()
                                            ->arrayNode('config')
                                                ->ignoreExtraKeys()
                                                ->variablePrototype()->end()
                                                ->beforeNormalization()
                                                    ->castToArray()
                                                ->end()
                                            ->end()
                                        ->end()
                                    ->end()
                                ->end()
                                ->arrayNode('doctrine_processor_config')
                                    ->children()
                                        ->integerNode('global_limit')
                                            ->defaultNull()
                                            ->min(1)
                                            ->max(200)
                                        ->end()
                                        ->arrayNode('limits')
                                            ->ignoreExtraKeys()
                                            ->integerPrototype()->end()
                                            ->beforeNormalization()
                                                ->castToArray()
                                            ->end()
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end() // end coroutines
                    ->end()
                ->end() // platform
                ->arrayNode('session')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_data_bytes')
                            ->defaultValue(4096)
                        ->end()
                        ->integerNode('max_active_sessions')
                            ->defaultValue(1024)
                        ->end()
                    ->end()
                ->end() // session
            ->end();

        return $this->builder;
    }

    public static function fromTreeBuilder(): self
    {
        return new self(new TreeBuilder(self::CONFIG_NAME));
    }

    /**
     * A handler's path is matched as it is: the whole path of the upgrade request, nothing else.
     */
    public static function isWebSocketPath(mixed $path): bool
    {
        return is_string($path) && preg_match('#^/[^?\#{}\s]*$#', $path) === 1;
    }
}
