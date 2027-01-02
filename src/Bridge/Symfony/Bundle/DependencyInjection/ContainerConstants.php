<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection;

interface ContainerConstants
{
    public const string PARAM_COROUTINES_ENABLED = 'swoole_bundle.coroutines_support.enabled';

    public const string PARAM_COROUTINES_MAX_SVC_INSTANCES = 'swoole_bundle.coroutines_support.max_service_instances';

    public const string PARAM_COROUTINES_MAX_IDLE_SVC_INSTANCES =
        'swoole_bundle.coroutines_support.max_idle_service_instances';

    public const string PARAM_COROUTINES_STATEFUL_SERVICES = 'swoole_bundle.coroutines_support.stateful_services';

    public const string PARAM_COROUTINES_COMPILE_PROCESSORS = 'swoole_bundle.coroutines_support.compile_processors';

    public const string PARAM_COROUTINES_DOCTRINE_COMPILE_PROCESSOR_CONFIG =
        'swoole_bundle.coroutines_support.doctrine_compile_processor.config';

    /**
     * The classes the compile stripped `final` from, which every process loading the container strips again.
     */
    public const string PARAM_COROUTINES_FINAL_CLASSES = 'swoole_bundle.coroutines_support.final_classes';

    public const string PARAM_CACHE_FOLDER = 'swoole_bundle';

    public const string TAG_STATEFUL_SERVICE = 'swoole_bundle.stateful_service';

    public const string TAG_DECORATED_STATEFUL_SERVICE = 'swoole_bundle.decorated_stateful_service';

    public const string TAG_SAFE_STATEFUL_SERVICE = 'swoole_bundle.safe_stateful_service';

    public const string TAG_UNMANAGED_FACTORY = 'swoole_bundle.unmanaged_factory';

    public const string TAG_STABILITY_CHECKER = 'swoole_bundle.stability_checker';

    public const string TAG_DISPOSER = 'swoole_bundle.disposer';

    public const string TAG_HEALTH_CHECK = 'swoole_bundle.health_check';

    public const string TAG_WEBSOCKET_HANDLER = 'swoole_bundle.websocket_handler';

    /**
     * The paths that have a WebSocket handler, which are the paths of the handshake routes.
     */
    public const string PARAM_WEBSOCKET_PATHS = 'swoole_bundle.websocket.paths';

    public const string PARAM_BLACKFIRE_MONITORING_ENABLED = 'swoole_bundle.blackfire_monitoring.enabled';
}
