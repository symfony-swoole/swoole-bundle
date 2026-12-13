# Swoole Bundle Configuration

Documentation of available configuration parameters. See also symfony [bundle configuration](./../src/Bridge/Symfony/Bundle/DependencyInjection/Configuration.php) file or [swoole documentation](https://wiki.swoole.com/en/#/)/[openswoole documentation](https://openswoole.com/docs).

## HTTP Server

*Example*:

```yaml
swoole:
  http_server:
    port: 9501
    host: 0.0.0.0
    # one of: process (default), base, iouring (available for openswoole 26.2+ only)
    running_mode: process 
    socket_type: tcp
    ssl_enabled: false
    trusted_hosts: localhost,127.0.0.1
    trusted_proxies:
      - '*'
      - 127.0.0.1/8
      - 192.168.2./16

    # enables static file serving
    static: advanced
    # equals to:
    # ---
    # static:
    #     public_dir: '%kernel.project_dir%/public'
    #     strategy: advanced
    #     mime_types: ~
    # ---
    # strategy can be one of: (default) auto, off, advanced, default
    #   - off: turn off feature
    #   - auto: use 'advanced' when debug enabled or not production environment
    #   - advanced: use request handler class \SwooleBundle\SwooleBundle\Server\RequestHandler\AdvancedStaticFilesServer
    #   - default: use default swoole static serving (faster than advanced, but supports less content types)
    # ---
    # mime types registration by file extension for static files serving in format: 'file extension': 'mime type'
    # this only works when 'static' strategy is set to 'advanced'
    #
    #   mime_types:
    #       '*': 'text/plain' # fallback override
    #       customFileExtension: 'custom-mime/type-name'
    #       sqlite: 'application/x-sqlite3'

    # enables hot module reload using inotify - see docs/hot-module-reload.md for which changes a
    # reload can apply, and what happens with a change that needs a full server restart
    hmr:
      enabled: auto
    # hmr enabled can be one of: off, (default) auto, inotify, stat, external
    #   - off: turn off feature
    #   - auto: use inotify if installed in the system, otherwise stat (polling); debug only
    #   - inotify: use inotify
    #   - stat: poll file modification times from PHP (no inotify extension) and trigger a graceful
    #     worker reload. Use when inotify is unavailable/unreliable, e.g. macOS / Docker bind mounts.
    #   - external: dump files included before server start to text files,
    # files are parsed and used in swoole entrypoint command to decide if hard/soft reload is needed
    # files location, usually %kernel.cache_dir%/swoole_bundle/
    #
    #    hmr:
    #        enabled: external
    #        file_path: '%swoole_bundle.cache_dir%'

    # enables api server on specific port
    # by default it is disabled (can be also enabled using --api flag via cli)
    api: true
    # equals to:
    # ---
    # api:
    #     enabled: true
    #     host: 0.0.0.0
    #     port: 9200

    # enables the liveness endpoint on a separate port, served by a process of its own
    # so that it keeps answering while every worker is busy
    # by default it is disabled
    healthcheck: true
    # equals to:
    # ---
    # healthcheck:
    #     enabled: true
    #     host: 0.0.0.0
    #     port: 9300
    #     path: /healthz
    #     # only relevant once the project registers a HealthCheck, see docs/swoole-health.md
    #     checks:
    #         interval: 5
    #         staleness_threshold: 15

    # additional swoole symfony bundle services
    services:

      # see: \SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\TrustAllProxiesRequestHandler
      trust_all_proxies_handler: true

      # see: \SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\CloudFrontRequestFactory
      cloudfront_proto_header_handler: true

      # see: \SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\WithProfiler
      blackfire_profiler: false

      # see: \SwooleBundle\SwooleBundle\Bridge\Blackfire\Monitoring\WithApm
      blackfire_monitoring: false

      # see: \SwooleBundle\SwooleBundle\Bridge\Tideways\Apm\WithApm
      tideways_apm:
        enabled: false
        service_name: 'app_name' # service name for Tideways APM UI

      # enable swoole logging
      access_log:
        enabled: false
        # define custom format or use some from AccessLogFormatter
        format: '!php/const: SwooleBundle\SwooleBundle\Bridge\Log\SimpleAccessLogFormatter::FORMAT_COMMON_TIME'
        # whatever register monolog line formatter service
        register_monolog_formatter_service: true
        # service id, can be used in monolog -> handlers -> formatter
        monolog_formatter_service_name: 'monolog.formatter.line.swoole.access_log'
        # custom line formatter format, extra section is used by monolog processors
        monolog_formatter_format: "%%message%% %%context%% %%extra%%\n"

    # swoole http server settings
    # see https://openswoole.com/docs/modules/swoole-server/configuration
    settings:
      user: some-user
      group: some-group
      # user and group for worker and task worker child processes

      reactor_count: 2
      worker_count: 4
      # when not set, swoole sets these are automatically set based on count of host CPU cores

      log_level: auto
      # can be one of: (default) auto, debug, trace, info, notice, warning, error
      #   - auto: when debug set to debug, when not set to notice
      #   - {debug,trace,info,notice,warning,error}: see swoole configuration

      log_file: '%kernel.logs_dir%/swoole_%kernel.environment%.log'
      pid_file: /var/run/swoole_http_server.pid

      buffer_output_size: 2097152
      # in bytes, 2097152b = 2 MiB

      package_max_length: 8388608
      # in bytes, 8388608b = 8 MiB

      worker_max_request: 0
      # integer >= 0, indicates the number of requests after which a worker reloads automatically
      # This can be useful to limit memory leaks
      # Refused together with task_worker.commands while coroutines are off - see
      # docs/swoole-task-worker-commands.md#worker_max_request
      worker_max_request_grace: ~
      # 'grace period' for worker reloading. If not set, default is worker_max_request / 2. Worker reloads
      # after 'worker_max_request + rand(0,worker_max_request_grace)' requests

      dispatch_mode: ~
      # can be one of: round_robin, fixed, preemptive, ip, uid (default: unset, swoole uses "fixed")
      # decides how the master hands a request to a worker
      #   - fixed: worker picked from the connection's file descriptor, so a connection is pinned to one
      #     worker. Behind a proxy that keeps upstream connections alive, requests on the same connection
      #     queue behind whatever that worker is busy with, even when other workers are idle
      #   - preemptive: request goes to an idle worker. Recommended when request handling blocks, i.e.
      #     when coroutines are off
      #   - round_robin: request goes to the next worker in turn, busy or not
      #   - ip / uid: worker chosen by hashing the client IP or a bound user id
      # note: round_robin and preemptive are not hash based, so the connect and close events are treated
      # as unsafe and are not emitted
      
      upload_tmp_dir: /tmp
      # directory for temporary files upload

      http_compression: true
      # default false, enables HTTP compression for responses
      # gzip, deflate, brotli, zstd (swoole >= 6.0.0) compression algorithms are supported
      # swoole need to be compiled with zlib, brotli or zstd to work
      # `$response->end()` uses configured compression automatically, 
      # `$response->write()` and `$response->sendfile()` does not use compression

      http_compression_level: 4
      # can be from 1 to 9, where 1 is the fastest and 9 is the slowest compression

  task_worker: # task workers' specific settings
    services:
      reset_handler: true # default true, set to false to disable services resetter on task processing end
    settings:
      worker_count: 2 # one of: positive number, "auto", or null to disable creation of task worker processes (default: null)
    # EXPERIMENTAL - long running console commands run inside task worker processes.
    # Each entry claims one task worker. An entry may be a single command line, or a list of
    # command lines sharing that one worker - the list form requires platform.coroutines.enabled.
    # worker_count defaults to the number of entries when omitted.
    # See docs/swoole-task-worker-commands.md before using this.
    commands:
      - 'messenger:consume default --memory-limit=512M'
      -
        - 'messenger:consume scheduling --memory-limit=170M'
        - 'app:projection:run --memory-limit=170M'
  platform:
    # Says on every log record which worker, which coroutine and which console command wrote it, as
    # `worker`, `cid` and `command` in the record's extra.
    # See docs/swoole-logging-context.md.
    logging:
      worker_context: true # default false, since it changes what every line of an existing log looks like
    fiber_context: 
      enabled: auto # can be one of: auto, true, false (default: auto, runtime change only works for openswoole, for swoole use ini setting to enable)
    # EXPERIMENTAL. Opens step-debugging sessions from PHP, which is the only way to debug a swoole
    # server: xdebug decides once per worker process, at fork time, so its own start_with_request and
    # the XDEBUG_SESSION cookie it looks for never see a request.
    # See docs/swoole-xdebug.md before using this.
    xdebug:
      enabled: true      # registers the attach handlers; they no-op where the extension is not loaded
      requests: trigger  # can be one of: off, trigger, always. trigger = only when the request carries
                         # XDEBUG_SESSION or XDEBUG_TRIGGER as a cookie or query parameter
      workers: false     # attach every worker, http and task, as it starts - the only thing that
                         # reaches code no request runs, at the cost of a connect attempt per worker
      tasks: false       # attach a task worker when a task arrives - reaches message handlers running
                         # over the task transport, and costs nothing while the queue is empty
    coroutines:
      enabled: false
      # default false. when enabled, swoole coroutine hooks for IO apis get activated
      # (https://openswoole.com/docs/modules/swoole-coroutine-enableCoroutine) and all stateful services
      # are being used in contextual way with multiple instances for each service
      # (https://openswoole.com/article/isolating-variables-with-coroutine-context)
      max_coroutines: 100
      # default value is 100000, if not set
      # (https://openswoole.com/docs/modules/swoole-server/configuration#max_coroutine)
      max_concurrency: 100
      # default value is null, if not set
      # how many requests of a worker run at once; the rest wait for a turn, in the order they came. It also limits
      # the amount of proxified service instances. In http workers it is enforced by the bundle's request handler on
      # both runtimes, and OpenSwoole's Co::set() limit is lifted there: its coroutines over the limit spin and still
      # hold their requests. Task workers keep OpenSwoole's Co::set() limit on how many tasks run at once (Swoole has
      # no such option).
      max_queued_requests: 100
      # default null, which means the same as max_concurrency. A worker answers 503 (Retry-After: 1) to a request
      # once this many are already waiting for a turn. Each waiting request holds its memory (some 90 KiB on Swoole
      # and 145 KiB on OpenSwoole before the application touches it), so without a bound a worker past saturation
      # would hold all its clients send until memory_limit. Raise it to absorb longer bursts.
      max_service_instances: 100
      # default is the same as max_concurrency, if not set, or max_coroutines if max_concurrency is not set
      # it is important to limit the amount of stateful service instances, that need to be created,
      # otherwise there would be at least so many service instances as coroutines, which might be quite enough
      # regarding how much coroutines can be run concurrently (e.g. 100000)
      # this number is by default equal to max_concurrency or max_coroutines, since it doesn't make sense to have
      # more stateful services than coroutines, but sometimes it might have sense to have less instances (e.g. if max_coroutines is too high)
      max_idle_service_instances: 4
      # default null, if not set: a pool keeps every instance given back, so a burst of concurrent requests leaves as
      # many instances behind as it had at once, for the life of the worker - for a database connection, that many
      # sessions open on the database server. Set, a pool keeps at most this many instances given back (0 keeps none)
      # and drops the rest, handing each to its disposer (see Disposers below): a DBAL connection is closed.
      # A stateful service's tag can set its own with the `idle_limit` attribute.
      stateful_services:
        - SomeStatefulServiceId
          # add stateful service ids which need to be proxified and the bundle cannot detect them alone
          # check the section below about coroutines usage
      compile_processors:
        - class: ProcessorClass1
          priority: 10
          config: [] # all data will be propagated to the processor constructor, this attribute is not needed
        - ProcessorClass2 # default priority
          # register classes implementing the CompileProcessor interface
          # check the section below about coroutines usage
      # configuration options for doctrine processor - set instance limits for each connection type, or global limit
      doctrine_processor_config:
        # max connections in each swoole process for each doctrine connections, default is max_service_instances
        global_limit: 10
        limits:
          # connection with name 'default' will have max 9 instances per swoole process, if not set, default is global_limit
          default: 9
```

## Session Storage

Session storage backed by an OpenSwoole Table (shared memory). See [swoole-session.md](./swoole-session.md) for full details.

To enable, configure both the swoole bundle and Symfony's framework session:

```yaml
# config/packages/swoole.yaml
swoole:
    session:
        max_data_bytes: 4096          # max bytes of serialized session data per record (default: 4096)
        max_active_sessions: 1024     # max concurrent sessions; rounded up to next power of 2 by OpenSwoole (default: 1024)

# config/packages/framework.yaml
framework:
    session:
        storage_factory_id: swoole_bundle.session.table_storage_factory
        # Optional: delegate persistence to a custom PHP SessionHandlerInterface service
        # (e.g. Symfony's PdoSessionHandler). When set, the bundle adapts the handler to
        # its internal Storage interface. See swoole-session.md for limitations.
        # handler_id: App\Session\PdoSessionHandler
        cookie_lifetime: 3600
        # GC is read from PHP ini (session.gc_probability / session.gc_divisor) unless overridden here:
        # gc_probability: 1
        # gc_divisor: 100
```

| Option | Default | Description |
| --- | --- | --- |
| session.max_data_bytes | 4096 | Maximum size in bytes of serialized session data per record |
| session.max_active_sessions | 1024 | Maximum concurrent session records; OpenSwoole rounds up to the next power of 2 |

**Constraints:**

- Session key must not exceed 63 bytes (OpenSwoole Table key limit).
- Table size is fixed at server start; it cannot grow dynamically.

## Additional info for coroutines usage

**WARNING!!! Coroutines usage in Symfony is highly EXPERIMENTAL at this stage. It still needs to be tested properly.
There may be changes in the configuration/implementation in later releases.**

Current implementation wupports coroutines in the web server and in task workers,
but no one has ever tested this approach in real life application. The feature was merged because it
was easier for maintenance. It is not recommended to use this feature in production yet.

To be able to use coroutines in a Symfony app, it is mandatory to change all stateful services of the app into special
proxies, which preserve separate state for each coroutine context. This bundle has a Proxifier service, which modifies
the Symfony container for each stateful service. The proxification phase happens during application compiling
(in a compiler pass).

There are some generally known services registered, which need to be proxified. Additionally, all services implementing
the `Symfony\Contracts\Service\ResetInterface` are proxified as well. For convenience it is also possible to register
stateful services to be processed by the bundle using 3 ways:
 - using `coroutines_support.stateful_services` configuration option
 - using compile processors
 - using the `swoole_bundle.stateful_service` service tag

**ANOTHER WARNING!!! This feature is dependent on the PHP FFI extension and [`lisachenko/z-engine`](https://github.com/lisachenko/z-engine),
which changes the engine's own structures at runtime. Feel free to reconsider usage of coroutines.**

The Z-Engine library is used to remove the `final` flag from classes in PHP runtime, because to make a proxy
for a class, tha class cannot be final by design. This is a working solution for final classes from 3rd party
libraries. Other solutions are considered, but none of them seems to be better than this one. Any better ideas
are appreciated.

To work as intended, install `lisachenko/z-engine` for your PHP minor version:

```shell script
composer require lisachenko/z-engine
```

Its releases so far have no engine definitions for Linux on arm64 (aarch64, e.g. Docker on Apple silicon); there,
until the next release, require the branch of your PHP version instead: `lisachenko/z-engine:8.4.x-dev`,
`lisachenko/z-engine:8.5.x-dev` or `lisachenko/z-engine:8.6.x-dev`.

`swoole-bundle/z-engine`, the fork the bundle used to need, is not needed any more: replace it with
`lisachenko/z-engine`.

### Application kernel modification

To be able to use coroutines in your application the following trait has to be used in the application kernel class:
`SwooleBundle\SwooleBundle\Bridge\Symfony\Kernel\CoroutinesSupportingKernel`. 

This trait will disable state resetting of the app kernel while cloning it and makes some default overrides 
and initializations.

The custom kernel also has to implement the `Symfony\Component\HttpKernel\CacheWarmer\WarmableInterface` interface, 
which is used to patch the kernel container for correct functioning of the cache warmup process for coroutines usage.

Since Symfony 8.1 the `Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait` carries `initializeContainer()` and
`getContainerBaseClass()` of its own, which collide with the ones this trait provides. A kernel using both traits has
to say which wins, and it has to be this one - it installs the blocking container and the container modifications
coroutines depend on, and it still defers to the same `Kernel` implementation `MicroKernelTrait` would have reached:

```php
final class Kernel extends BaseKernel
{
    use CoroutinesSupportingKernel;
    use MicroKernelTrait {
        CoroutinesSupportingKernel::initializeContainer insteadof MicroKernelTrait;
        CoroutinesSupportingKernel::getContainerBaseClass insteadof MicroKernelTrait;
    }
}
```

Naming a method `MicroKernelTrait` does not declare is harmless, so the same code compiles on Symfony 7.4, 8.1 and 8.2.

### Proxification

To be able to run a Symfony app with Swoole coroutines without modifications of the app, this bundle implements
a technique, that identifies services critical for concurrent access (typically resettable services with request
scoped data) and enhances them to be safe for concurrent workload. It is done wia proxification this bundle
wraps the services to special proxies using the DI container. These proxies behave exactly as the same instance
types as the wrapped services, but under the hood, the proxies have a separate service instance for each coroutine.
This helps to hide and separate contextually scoped coroutine data under one service instance. With this technique, 
it is possible to achieve a correct non-blocking workloads with coroutines within Symfony apps without 
any code modification.

#### Final and readonly services

A proxy is a subclass of the service it wraps, so a service class has to be one PHP lets it extend.

- **`final` classes** are proxified as well: the bundle removes the `final` flag from them at runtime (through
  z-engine) before their proxy is loaded.
- **`readonly` classes** are proxified by a proxy that is `readonly` itself, which is the only kind of class
  PHP lets extend a readonly one. Nothing about the service changes - its properties stay readonly, and
  `ReflectionClass::isReadOnly()` still answers `true` for it. A readonly proxy keeps what an ordinary proxy
  keeps in static properties in constants instead, and reads the service's public properties by value.

Readonly is not the same as stateless, which is when proxifying a readonly service is worth it. A readonly
property can hold something mutable, and when that something is not a service of its own - a `CurlHandle`
in an HTTP client is the typical case - the client is the only thing that can be pooled:

```php
final readonly class ApiClient
{
    private CurlHandle $handle;

    public function __construct()
    {
        $this->handle = curl_init();
    }
}
```

Listed in `stateful_services` (or tagged `swoole_bundle.stateful_service`), each coroutine then gets an
`ApiClient` - and a curl handle - of its own. When the mutable state a readonly service holds is a service
that is already pooled, such as an entity manager, the readonly service is safe to share as it is and does
not need a proxy at all.

Writing a property through the proxy fails the same way it fails on the service itself, since the property
is readonly either way.

The same goes for a factory tagged `swoole_bundle.unmanaged_factory` and for the objects it creates.
The factory is wrapped by an access interceptor, which for a readonly factory is readonly too; it
keeps its wrapped object and its interceptors in one mutable state object held by its only property,
so interceptors can still be set on it after it is built, as ProxyManager's interface allows. Each
object the factory creates is handed out as a pooled proxy, readonly when the object's class is.

### Compile processors

Compile processors are project/other-bundle level extensions where it is possible to setup proxification
of custom services unknown to the proxification mechanism in this bundle. The intention is to have a programmatic
way to proxify chosen services or to add special tags to services ina a dynamic way.

All compile processors have to implement the interface 
`K\SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor`.
Compile processors run in the proxification phase of the `StatefulServicePass` compiler pass at the end of application
compilation. 

Two services are accessible in the compile processor:
- Symfony container builder (you can use it the same way as in casual compiler passes)
- proxifier from this bundle (you can use it to proxify any service directly)

This is an example compile processor:

```php
<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\DependencyInjection\CompilerPass;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\ServiceProxifier;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\SleepingCounter;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class SleepingCounterCompileProcessor implements CompileProcessor
{
    public function process(ContainerBuilder $container, ServiceProxifier $proxifier): void
    {
        // this line can be achieved by registering FQCN to the coroutines_support.stateful_services configuration
        $proxifier->proxifyService(SleepingCounter::class);
    }
}
```

### Special tags

This bundle provides 6 special tags for marking some services to be handled specially, so they can safely run 
in multiple coroutine contexts:

- `swoole_bundle.stateful_service` - use to mark a service to be proxified
- `swoole_bundle.decorated_stateful_service` - use to mark a decorated service to be proxified. (the bundle needs to guess
  the decorated service in the decorated chain, which needs to be proxified, and there may be changes in this feature).
- `swoole_bundle.safe_stateful_service` - use to mark a resettable service as safe for coroutine usage, so it doesn't need to be proxified
- `swoole_bundle.unmanaged_factory` - use to mark services which create other stateful services (-> factories) outside of the SF container context, 
  e.g. in runtime (the point is to proxify those services in runtime)
- `swoole_bundle.stability_checker` - use this tag to mark a service as a stability checker
- `swoole_bundle.disposer` - use this tag to mark a service as a disposer

### Resetters

This bundle overrides Symfony resetting mechanism (`kernel.reset` tag), because the original mechanism is not well suited
for concurrent request processing. The main problem is that Symfony service resetter resets each already initialised 
service on each request, which would lock a service instance of each service for each coroutine serving a request.
But not all of the services may be needed to be available for the request. Such behaviour might produce unnecessary
slowdowns while handling requests, since there are srvice instance limits implemented into the bundle. That means
that requests that don't need specific services would need to wait for other requests (which may or may not need 
the same service instances as the waiting/blocked request), until they release the specific service instance.

This behaviour is problematic, so this bundle activates the resetting mechanism on each service instance only when 
it is used for the first time in the request (while assigning it for concrete coroutine in the service pool). When
the request does not need the specific service, it won't get assigned to the coroutine. This helps the app to serve requests
without unnecessary blocking, e.g. when there are liveliness probes in the app that do not touch any database,
there is no need to assign a database connection for them. Since database connections (and maybe some other services) 
are expensive resources, they will be used on demand, not always.

By default, this bundle automatically extracts all the resetter methods from Symfony service resetter and assigns
them to the service pools for each resettable service. That means, there is no need to do anything special in the app.

Since Symfony 8.2 a `kernel.reset` tag can say when its method runs with the `on_shutdown` attribute. A method tagged
`on_shutdown: only` - the event dispatcher's `shutdown()`, `close()` of mailer and messenger transports, of lock stores
and of session handlers - runs only when the kernel shuts down, so it is no resetter: the bundle never runs it on a
pooled instance between requests, and a service whose `kernel.reset` tags carry nothing else is not pooled because of
them. `on_shutdown: flag` and no `on_shutdown` at all both mean a method run between requests, as before.

Sometimes there are special cases that emerge for using Symfony with coroutines turned on, like pinging DBAL connections
before the first query on each request (because the connections may be already closed, btw this bundle already has
a solution for this, using connection pingers 
from [swoole-bundle/resetter-bundle](https://github.com/symfony-swoole/resetter-bundle)).

For special cases like this, you can implement a custom service resetter. The resetter has to implement
the `SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Resetter` interface and has to be registered in the SF container
as a service. After that, you can configure any stateful service to use the resetter just by adding the resetter
service id to the stateful service tag like this:

```yaml
services:
  my_custom_resetter:
    class: My\Custom\ResetterClass

  some_stateful_service:
    class: My\Stateful\ServiceClass
    tags: [{ name: swoole_bundle.stateful_service, resetter: my_custom_resetter, reset_on_each_request: true}]
    
  some_SAFE_stateful_service:
      class: My\Stateful\SafeServiceClass
      tags: [{ name: swoole_bundle.safe_stateful_service, reset_on_each_request: true}]

  some_unmanaged_factory:
    class: My\Unmanaged\FactoryClass2
    tags: [{ name: swoole_bundle.unmanaged_factory, resetter: my_custom_resetter}]
```

By default, each resetted service is being reset on first usage during request. But there are some services, 
that need to be reset on each request. To activate this, use the `reset_on_each_request` attribute.

### Stability checkers

Stability checkers are services which make run-time checks for paired stateful services. They check,
if the paired service is stable and is able to be used for the next request (e.g. it can check if the entity manager is still open).
A stability checker usually doesn't have to be tagged manually, autoconfiguration will tag all services implementing
the `SwooleBundle\SwooleBundle\Bridge\Symfony\Container\StabilityChecker` interface automatically.

An example of a stability checker:

```php
<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Doctrine\ORM;

use Doctrine\ORM\EntityManager;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\StabilityChecker;
use UnexpectedValueException;

final class EntityManagerStabilityChecker implements StabilityChecker
{
    public function isStable(object $service): bool
    {
        if (!$service instanceof EntityManager) {
            throw new UnexpectedValueException(\sprintf('Invalid service - expected %s, got %s', EntityManager::class, \get_class($service)));
        }

        return $service->isOpen();
    }

    public static function getSupportedClass(): string
    {
        return EntityManager::class;
    }
}
```

When the checker returns false, the coroutine engine will forget the unstable service and will fetch a fresh instance
from the DI container. Otherwise, the engine will mark the service instance as unused and will assign it to a coroutine 
in the next web request.

The bundle ships checkers for Doctrine's entity managers and DBAL connections, and for the event dispatchers it pools -
the application's and every firewall's, with or without the debug dispatcher around them. An event dispatcher sorts an
event's listeners the first time it dispatches it, and builds each lazy listener on the way; when building one throws,
it keeps the listeners sorted so far as the whole list and never sorts that event again. On Symfony 8.2 that list is
empty, so a pooled debug dispatcher that failed this way once would have left out every `kernel.request` listener,
the router included, for every later request it served. The checker drops such a dispatcher when its request ends.

### Idle limits and disposers

A service pool keeps the instances coroutines give back, for the next coroutines to use. Without a limit it keeps
every one of them: a burst of concurrent requests leaves as many instances behind as were in use at once, for as long
as the worker lives. For most services that is memory, but an instance can hold a session on another server - a
database connection does - and each one kept is a session that server keeps open for nothing, until its own idle
timeout ends it (8 hours by default for MySQL's `wait_timeout`). A few workers after a few bursts can hold more
sessions than the database allows.

`max_idle_service_instances` caps how many a pool keeps, and the `idle_limit` attribute of the stateful service tag
sets it for one service:

```yaml
services:
  some_stateful_service:
    class: My\Stateful\ServiceClass
    tags: [{ name: swoole_bundle.stateful_service, limit: 20, idle_limit: 2 }]
```

`limit` is how many instances may be in use at once, `idle_limit` how many of them are kept once they are given back.
An instance given back to a pool that already keeps that many is dropped, and so is one its stability checker
rejects, and one the pool drains as a worker exits. A dropped instance is handed to the disposer of its class, which
lets go of what it holds: a disposer implements `SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Disposer`
and is tagged `swoole_bundle.disposer` by autoconfiguration, as stability checkers are. The bundle's own,
`ConnectionDisposer`, closes a DBAL connection, so its session on the database ends as it is dropped. A class without
a disposer is let go of as PHP collects it.

A coroutine gives its instances back as it ends, but before it has ended. A coroutine taking one from the free pool
takes one whose coroutine has ended, and when all of them are still on their way out, waits the moment it takes for one
to be gone - so an instance is never used by two coroutines that are both still running.

## Opcache problems

This bundle overrides generated Symfony container class, it renames the original container class (and corresponding filename)
and generates a new container class which extends the original class.

Including these two relatively big classes into the engine at runtime somehow corrupts the Opcache 
(in cases where `opcache.enable_cli` is enabled, which can save some RAM, not sure why) and results in segmentation fault. 
That is why this bundle generates a blacklist file which can be used for the `opcache.blacklist_filename` setting. 
With this blacklist file, Opcache can still be enabled for CLI and there are no segmentation faults.
The generated file is stored under this path: `{$PROJECT_DIR}/var/cache/{$ENV}/swoole_bundle/opcache/blacklist.txt`