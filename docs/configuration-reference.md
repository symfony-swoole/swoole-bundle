# Configuration reference

This page lists every option of the bundle. You set the options in `config/packages/swoole.yaml`, under the root
key `swoole`. Topic pages explain the features, and each section here links to its topic page.

To print the full default configuration, run this command:

```sh
bin/console config:dump-reference swoole
```

To print the values that your application uses, run this command:

```sh
bin/console debug:config swoole
```

OPcache, the JIT and io_uring are settings of PHP and of the extension, not options of the bundle.
[Performance settings](performance-settings.md) covers them.

## Full default configuration

The block below is the output of `bin/console config:dump-reference swoole`, without its first comment line. Its
comments are the descriptions from
[`Configuration.php`](../src/Bridge/Symfony/Bundle/DependencyInjection/Configuration.php). To regenerate the
block, run the command again.

> [!NOTE]
> The values of `swoole.http_server.running_mode` depend on the extension that is loaded when the command runs.
> This block was generated with an OpenSwoole that defines `OPENSWOOLE_IO_URING`, so it lists `iouring`.

```yaml
swoole:
    http_server:
        host:                 0.0.0.0
        port:                 9501
        trusted_hosts:        []
        trusted_proxies:      []
        running_mode:         process # One of "process"; "reactor"; "iouring"
        socket_type:          tcp # One of "tcp"; "tcp_ipv6"; "udp"; "udp_ipv6"; "unix_dgram"; "unix_stream"
        ssl_enabled:          false
        hmr:
            enabled:              auto # One of "off"; "auto"; "inotify"; "stat"; "external"
            file_path:            '%swoole_bundle.cache_dir%'
        api:
            enabled:              false
            host:                 0.0.0.0
            port:                 9200

        # Liveness endpoint served by a dedicated process, unaffected by worker pool saturation.
        healthcheck:
            enabled:              false
            host:                 0.0.0.0
            port:                 9300
            path:                 /healthz

            # Scheduling of the health checks registered by the project. Ignored when none is registered.
            checks:

                # Seconds between two passes over every registered check.
                interval:             5

                # Seconds after which a verdict no longer counts as current and the endpoint reports unhealthy.
                staleness_threshold:  15

        # WebSocket connections on a port of their own, handled by services of the application, a handler per path. The handshake goes through the kernel.
        websocket:
            enabled:              false
            host:                 0.0.0.0

            # Never the port of the HTTP server, the API server or the healthcheck.
            port:                 9502

            # Path => id of a service implementing WebSocketHandler. A handler with the #[AsWebSocketHandler] attribute needs no entry here.
            handlers:

                # Prototype
                path:
                    service:              ~ # Required

                    # Lets the messages of one connection be handled side by side instead of one after another.
                    concurrent:           false
            settings:

                # Bytes. A longer message closes the connection with 1009.
                max_frame_size:       262144

                # Seconds between the pings the server sends; 0 sends none.
                ping_interval:        25

                # Seconds without a frame from the client - a pong counts - before the server closes the connection with 1001; 0 never does.
                idle_timeout:         60

                # Offered at the handshake, in order of preference.
                subprotocols:         []

                # Bytes queued for a connection from which push() answers false.
                buffer_high_watermark: 1048576

                # Bytes queued down to which it drains before onWritable().
                buffer_low_watermark: 65536

                # Open WebSocket connections the server keeps track of, in memory allocated at start. A handshake over it is answered 503.
                max_connections:      10000

                # Messages of one connection that may wait for its handler to return. One more closes the connection with 1013.
                max_pending_messages: 1024
        static:
            strategy:             auto # One of "off"; "default"; "advanced"; "auto"
            public_dir:           '%kernel.project_dir%/public'

            # File extensions to mime types map.
            mime_types:           []
        exception_handler:
            type:                 auto # One of "json"; "production"; "symfony"; "custom"; "auto"
            verbosity:            auto # One of "trace"; "verbose"; "default"; "auto"
            handler_id:           null
        services:
            debug_handler:        null # Deprecated (Since k911/swoole-bundle 0.11: The "debug_handler" option is deprecated. It is no longer needed to provide debug http kernel.)
            trust_all_proxies_handler: false
            cloudfront_proto_header_handler: false
            blackfire_profiler:   false
            blackfire_monitoring: false
            tideways_apm:
                enabled:              false
                service_name:         web
            access_log:
                enabled:              false
                format:               null
                register_monolog_formatter_service: null
                monolog_formatter_service_name: null
                monolog_formatter_format: null
        settings:
            log_file:             '%kernel.logs_dir%/swoole_%kernel.environment%.log'
            log_level:            auto # One of "auto"; "debug"; "trace"; "info"; "notice"; "warning"; "error"
            pid_file:             null
            buffer_output_size:   2097152
            package_max_length:   8388608
            worker_count:         1
            reactor_count:        1
            worker_max_request:   0
            worker_max_request_grace: null
            worker_max_wait_time: null
            dispatch_mode:        null # One of null; "round_robin"; "fixed"; "preemptive"; "ip"; "uid"
            upload_tmp_dir:       /tmp
            user:                 ~
            group:                ~
            http_compression:     false
            http_compression_level: 4
    task_worker:
        services:
            reset_handler:        true
        settings:
            worker_count:         null

        # EXPERIMENTAL. Long running console commands to run inside task worker processes. Each entry is one task worker. An entry may be a single command line, or a list of command lines to run side by side in that one worker - which requires platform.coroutines.enabled.
        commands:

            # Prototype
            -                     []
    platform:
        logging:

            # Adds worker, cid and command to the extra of every monolog record, so a line of a log every worker and every coroutine writes to says which of them wrote it. Off by default, because it changes what every log line looks like.
            worker_context:       false
        fiber_context:
            enabled:              auto # One of "auto"; "off"; "on"

        # EXPERIMENTAL. Opens step-debugging sessions from PHP, which is the only way to debug a swoole server: xdebug decides once per worker process, at fork time, so its own start_with_request and the XDEBUG_SESSION cookie it looks for can never see a request.
        xdebug:

            # Registers the attach handlers. They cost one function_exists call where the extension is not loaded, and are guarded at runtime rather than at compile time on purpose - a container compiled without xdebug is reused by a process that has it, which is what switching the debugger on by recreating a container does.
            enabled:              true

            # When an http request attaches its worker. trigger: only when the request carries XDEBUG_SESSION or XDEBUG_TRIGGER as a cookie or query parameter, which is what a browser debugging extension sets.
            requests:             trigger # One of "off"; "trigger"; "always"

            # Attach every worker, http and task alike, as it starts. The only way to reach code that no request runs - message handlers, projections, long running commands, boot itself. Unconditional, so each worker pays a connection attempt.
            workers:              false

            # Attach a task worker when a task arrives. Reaches message handlers running over the task transport, and unlike workers costs nothing while the queue is empty.
            tasks:                false
        coroutines:
            enabled:              false
            max_coroutines:       100000
            max_concurrency:      null

            # How many requests of a worker may wait for a turn while max_concurrency of them run; one over that is answered 503 at once. Null means as many as max_concurrency. Each waiting request holds its memory.
            max_queued_requests:  null
            max_service_instances: null
            max_idle_service_instances: null
            stateful_services:    []
            compile_processors:

                # Prototype
                -
                    class:                ~
                    priority:             0
                    config:               []
            doctrine_processor_config:
                global_limit:         null
                limits:               []
    session:
        max_data_bytes:       4096
        max_active_sessions:  1024
```

## HTTP server

`swoole.http_server` configures the server that `swoole:server:run` and `swoole:server:start` start. Some
options have a command-line option that overrides them for one run.
[Server options](console-commands.md#server-options) lists those command-line options.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.http_server.host` | string, not empty | `0.0.0.0` | Address that the server listens on. `0.0.0.0` listens on every IPv4 interface. |
| `swoole.http_server.port` | integer from 0 to 65535 | `9501` | Port that the server listens on. With `0`, the server listens on a free port that the operating system picks. |
| `swoole.http_server.trusted_hosts` | list of strings, or one string with commas | `[]` | Host patterns that the bundle passes to `Request::setTrustedHosts()` of Symfony when the server starts. A string such as `localhost,127.0.0.1` becomes a list. With an empty list, the bundle leaves the trusted hosts of Symfony as they are. |
| `swoole.http_server.trusted_proxies` | list of strings, or one string with commas | `[]` | Proxy addresses that the bundle passes to `Request::setTrustedProxies()` when the server starts. The bundle trusts the `X-Forwarded-For`, `X-Forwarded-Host`, `X-Forwarded-Port` and `X-Forwarded-Proto` headers from them. The entry `*` trusts every proxy, and works only when `swoole.http_server.services.trust_all_proxies_handler` is `true`. With an empty list, the bundle leaves the trusted proxies of Symfony as they are. |
| `swoole.http_server.running_mode` | enum: `process`, `reactor`, `iouring` | `process` | Mode of the server, which the bundle passes to the server constructor. `process` is `SWOOLE_PROCESS`: a master process accepts the connections and hands the requests to the workers. `reactor` is `SWOOLE_BASE`: each worker accepts and handles its own connections. `iouring` is `OPENSWOOLE_IO_URING`. It exists only on OpenSwoole, and only when the extension defines that constant. |
| `swoole.http_server.socket_type` | enum: `tcp`, `tcp_ipv6`, `udp`, `udp_ipv6`, `unix_dgram`, `unix_stream` | `tcp` | Socket type of the main listener. The values map to `SWOOLE_SOCK_TCP`, `SWOOLE_SOCK_TCP6`, `SWOOLE_SOCK_UDP`, `SWOOLE_SOCK_UDP6`, `SWOOLE_SOCK_UNIX_DGRAM` and `SWOOLE_SOCK_UNIX_STREAM`, in that order. |
| `swoole.http_server.ssl_enabled` | boolean | `false` | Adds `SWOOLE_SSL` to the socket type of the main listener. The bundle refuses `true` when the extension is built without SSL support. The bundle has no options for the certificate file and the key file. |

### Hot module reload

`swoole.http_server.hmr` configures hot module reload (HMR), which is **alpha**. HMR runs only when
`kernel.debug` is `true`. [Hot module reload](hot-module-reload.md) explains which changes a reload can apply.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.http_server.hmr.enabled` | enum: `off`, `auto`, `inotify`, `stat`, `external`. `false` means `off`. | `auto` | How the bundle finds changed files. `inotify` watches the files with the `inotify` extension and reloads the workers when a file changes. `stat` polls the modification times of the files from PHP, and reloads the workers in the same way. `auto` selects `inotify` when the `inotify` extension is loaded, and `stat` when it is not. `external` writes two lists of files for a script outside the server, and reloads nothing. `off` turns HMR off. |
| `swoole.http_server.hmr.file_path` | string, directory path | `%swoole_bundle.cache_dir%`, which is `%kernel.cache_dir%/swoole_bundle` | Used only with `external`. Directory of the two lists that the bundle writes at server start. `nonReloadableFiles.txt` lists every file loaded before the server started. `nonReloadableAppFiles.txt` lists the same files without those under `vendor/` and in the kernel cache directory. |

### API server

`swoole.http_server.api` configures the API server, a second listener of the server. The API server answers
`GET /api/server` with the status of the server, `PATCH /api/server` with a reload of the workers, and
`DELETE /api/server` with a shutdown. It also serves `/api/server/metrics` and `/healthz`.
`swoole:server:status` reads the API server. [Console commands](console-commands.md) describes that command.

> [!WARNING]
> The API server has no authentication. Anyone who can reach its port can reload or shut down the server.
> The default host, `0.0.0.0`, opens the port on every IPv4 interface. Set `swoole.http_server.api.host` to
> `127.0.0.1` to keep it to the machine.

`api: true` is a short form. It turns the API server on with the default host and port.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.http_server.api.enabled` | boolean | `false` | Turns the API server on. The `--api` option of the server commands also turns it on. |
| `swoole.http_server.api.host` | string, not empty | `0.0.0.0` | Address that the API server listens on, and that `swoole:server:status` connects to. The `--api-host` option of the server commands overrides it. |
| `swoole.http_server.api.port` | integer | `9200` | Port that the API server listens on, and that `swoole:server:status` connects to. The `--api-port` option of the server commands overrides it. |

### Liveness endpoint

`swoole.http_server.healthcheck` configures the liveness endpoint. A dedicated process serves it, on a port of its
own, so the endpoint keeps answering while every worker is busy. [Liveness endpoint](swoole-health.md) describes
the answers and how to add checks.

`healthcheck: true` is a short form. It turns the endpoint on with the default host, port and path.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.http_server.healthcheck.enabled` | boolean | `false` | Turns the liveness endpoint on. |
| `swoole.http_server.healthcheck.host` | string, not empty | `0.0.0.0` | Address that the endpoint listens on. |
| `swoole.http_server.healthcheck.port` | integer | `9300` | Port that the endpoint listens on. |
| `swoole.http_server.healthcheck.path` | string that starts with `/` | `/healthz` | Path of the endpoint. |
| `swoole.http_server.healthcheck.checks.interval` | integer, 1 or more, in seconds | `5` | Time between two runs of every health check that the project registers. Ignored when the project registers no check. |
| `swoole.http_server.healthcheck.checks.staleness_threshold` | integer, 1 or more, in seconds, not lower than `interval` | `15` | Age after which the result of a check no longer counts, and the endpoint reports the server as unhealthy. Ignored when the project registers no check. |

### WebSocket server

`swoole.http_server.websocket` adds a port to the server that takes WebSocket connections and hands them to
services of your application, a handler for each path. [WebSocket server](websocket.md) explains the handlers, the
handshake and what each extension supports.

`websocket: true` is a short form. It turns the port on with the default host, port and settings.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.http_server.websocket.enabled` | boolean | `false` | Turns the WebSocket port on. |
| `swoole.http_server.websocket.host` | string, not empty | `0.0.0.0` | Address that the WebSocket port listens on. |
| `swoole.http_server.websocket.port` | integer | `9502` | Port for WebSocket connections. It's a port of its own: never the port of the HTTP server, of the API server or of the liveness endpoint. |
| `swoole.http_server.websocket.handlers` | map of path to service id, or to `service` and `concurrent` | `{}` | The handler of each path. A path starts with `/` and has no query string and no placeholder. A service with the `#[AsWebSocketHandler]` attribute needs no entry. A path has one handler. |
| `swoole.http_server.websocket.handlers.<path>.service` | string, not empty | none, required | Id of a service that implements `WebSocketHandler`. |
| `swoole.http_server.websocket.handlers.<path>.concurrent` | boolean | `false` | With `false`, the messages of one connection are handled one after another, in the order they arrived. `true` lets them run side by side. It only matters when callbacks run in coroutines. |
| `swoole.http_server.websocket.settings.max_frame_size` | integer, 1 or more, in bytes | `262144` | Largest message the server takes. A longer one closes the connection with code 1009. A message longer than twice the limit is cut off by the extension, which drops the connection without a close frame. |
| `swoole.http_server.websocket.settings.ping_interval` | integer, 0 or more, in seconds | `25` | Time between the pings that the server sends to each connection. `0` sends none. |
| `swoole.http_server.websocket.settings.idle_timeout` | integer, 0 or more, in seconds | `60` | Time without any frame from the client, a pong included, after which the server closes the connection with code 1001. `0` never closes. Keep it above `ping_interval`. |
| `swoole.http_server.websocket.settings.subprotocols` | list of strings | `[]` | Subprotocols that the server speaks, in order of preference. The handshake picks the first one that the client offers. |
| `swoole.http_server.websocket.settings.buffer_high_watermark` | integer, 1 or more, in bytes | `1048576` | Amount of data queued for one connection from which `push()` answers `false`. |
| `swoole.http_server.websocket.settings.buffer_low_watermark` | integer, below `buffer_high_watermark`, in bytes | `65536` | Amount of queued data down to which a full buffer drains before `onWritable()` is called. |
| `swoole.http_server.websocket.settings.max_connections` | integer, 1 or more | `10000` | Number of open WebSocket connections that the server keeps track of, in shared memory that it allocates at start. A handshake over the limit is answered 503. |
| `swoole.http_server.websocket.settings.max_pending_messages` | integer, 1 or more | `1024` | Number of messages of one connection that may wait for its handler to return. One more closes the connection with code 1013. |

The bundle refuses `swoole.http_server.settings.dispatch_mode` `round_robin` and `preemptive` together with the
WebSocket port. Those modes hand the frames of one connection to different workers.

### Static files

`swoole.http_server.static` configures how the server serves files from the public directory. No topic page
covers static files. The `--serve-static` and `--public-dir` options of the server commands turn static files on
for one run.

`static: advanced` is a short form. It sets the strategy, and sets the public directory to its default.
`static: off` clears the public directory.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.http_server.static.strategy` | enum: `off`, `default`, `advanced`, `auto`. `false` means `off`. | `auto` | Who serves static files. `default` uses the static handler of the extension, the `enable_static_handler` and `document_root` server settings. That handler supports fewer content types than `advanced`. `advanced` uses the request handler `AdvancedStaticFilesServer` of the bundle, which reads `mime_types`. `auto` selects `advanced` when `kernel.debug` is `true` or the environment is not `prod`, and `off` otherwise. `off` serves no static files. |
| `swoole.http_server.static.public_dir` | string, existing directory | `%kernel.project_dir%/public` | Directory of the static files. The bundle refuses a directory that does not exist when static files are on. |
| `swoole.http_server.static.mime_types` | map of file extension to MIME type | `[]` | Used only with `advanced`. MIME types that the bundle adds to its own map, or replaces in it. The key `*` sets the type for extensions that the map does not list, which is `application/octet-stream` by default. The bundle refuses an empty extension or an empty type. |

This example sets two MIME types, one of them the fallback type:

```yaml
swoole:
    http_server:
        static:
            strategy: advanced
            mime_types:
                '*': text/plain
                sqlite: application/x-sqlite3
```

### Exception handler

`swoole.http_server.exception_handler` selects the handler that answers a request when the handling of the
request throws.

`exception_handler: json` is a short form. It sets the type, with `verbosity: auto` and no `handler_id`.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.http_server.exception_handler.type` | enum: `json`, `production`, `symfony`, `custom`, `auto`. `false` means `auto`. | `auto` | Handler for exceptions that reach the server. `json` answers with the exception as JSON, as `verbosity` sets. `production` answers `500` with a fixed plain-text message. `symfony` renders the error through the error handling of Symfony, and needs the `symfony/error-handler` package. `custom` uses the service that `handler_id` names. `auto` selects `production` in the `prod` environment, and `json` in all other environments. With any type other than `symfony`, the bundle turns off `handle_all_throwables` of the HTTP kernel, so that a PHP `Error` also reaches this handler. |
| `swoole.http_server.exception_handler.verbosity` | enum: `trace`, `verbose`, `default`, `auto`. `false` means `auto`. | `auto` | Used only with `json`. `default` writes the code and the message. `verbose` adds the class, the file and the line. `trace` adds the stack trace. Each level also writes the previous exception, one level deep. `auto` writes as `default` in the `prod` environment, as `trace` when `kernel.debug` is `true`, and as `verbose` otherwise. |
| `swoole.http_server.exception_handler.handler_id` | string, service ID, or `null` | `null` | Used only with `custom`. ID of a service that implements `SwooleBundle\SwooleBundle\Server\RequestHandler\ExceptionHandler\ExceptionHandler`. |

### Optional services

`swoole.http_server.services` turns on optional request handlers and integrations.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.http_server.services.debug_handler` | boolean or `null` | `null` | **Deprecated** since `k911/swoole-bundle` 0.11. It has no effect. |
| `swoole.http_server.services.trust_all_proxies_handler` | boolean | `false` | Registers `TrustAllProxiesRequestHandler`. When `swoole.http_server.trusted_proxies` contains `*`, the handler trusts `127.0.0.1` and the remote address of each request as proxies, for the `X-Forwarded-*` headers. Without `*`, the handler does nothing. |
| `swoole.http_server.services.cloudfront_proto_header_handler` | boolean | `false` | Registers `CloudFrontRequestFactory`, which copies the `CloudFront-Forwarded-Proto` request header to `X-Forwarded-Proto`. Symfony reads `X-Forwarded-Proto` only from a trusted proxy. |
| `swoole.http_server.services.blackfire_profiler` | boolean | `false` | Profiles each request that carries the `X-Blackfire-Query` header with Blackfire. Needs the Blackfire PHP extension. [Blackfire](swoole-blackfire.md) has the details. |
| `swoole.http_server.services.blackfire_monitoring` | boolean | `false` | Records each request as a Blackfire monitoring transaction. Needs the `blackfire/php-sdk` package. Without the package, the bundle ignores the option. |
| `swoole.http_server.services.tideways_apm.enabled` | boolean | `false` | Profiles each request with Tideways APM. Needs the Tideways PHP extension. Without the extension, the bundle ignores the option. |
| `swoole.http_server.services.tideways_apm.service_name` | string | `web` | Service name that Tideways shows. A blank name or `null` becomes `web`. |
| `swoole.http_server.services.access_log.enabled` | boolean | `false` | Writes an access log line for each request to the Monolog channel `swoole.access_log`, on `kernel.terminate`. [Access logs](swoole-access-logs.md) has the details. |
| `swoole.http_server.services.access_log.format` | string or `null` | `null` | Format of the access log line, in the syntax of Apache `mod_log_config`. `null` uses `SimpleAccessLogFormatter::FORMAT_COMMON`, which is `%h %l %u %t "%r" %>s %b`. The other `FORMAT_*` constants of `SwooleBundle\SwooleBundle\Bridge\Log\SimpleAccessLogFormatter` hold more formats. To use one, write the tag without quotes: `format: !php/const SwooleBundle\SwooleBundle\Bridge\Log\SimpleAccessLogFormatter::FORMAT_COMMON_TIME`. [Format directives](swoole-access-logs.md#format-directives) lists the directives. |
| `swoole.http_server.services.access_log.register_monolog_formatter_service` | boolean or `null` | `null`, which means `false` | Registers a Monolog `LineFormatter` service for the access log. A Monolog handler can use the service as its `formatter`. |
| `swoole.http_server.services.access_log.monolog_formatter_service_name` | string or `null` | `null` | ID of the formatter service. `null` uses `monolog.formatter.line.swoole.access_log`. |
| `swoole.http_server.services.access_log.monolog_formatter_format` | string or `null` | `null` | Format of the formatter service. `null` uses `"%%message%% %%context%% %%extra%%\n"`. |

### Server settings

`swoole.http_server.settings` holds the options that the bundle passes to the server with `Server::set()`. The
description of each option names the server setting that it maps to. The
[Swoole documentation](https://wiki.swoole.com/en/#/) and the
[OpenSwoole server configuration](https://openswoole.com/docs/modules/swoole-server/configuration) describe the
settings. The bundle refuses keys that this table does not list.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.http_server.settings.log_file` | string, file path | `%kernel.logs_dir%/swoole_%kernel.environment%.log` | File that the extension writes its own log to. Server setting `log_file`. |
| `swoole.http_server.settings.log_level` | enum: `auto`, `debug`, `trace`, `info`, `notice`, `warning`, `error` | `auto` | Lowest level that the extension logs. Server setting `log_level`, with the matching `SWOOLE_LOG_*` constant. `auto` selects `debug` when `kernel.debug` is `true`, and `notice` otherwise. |
| `swoole.http_server.settings.pid_file` | string or `null` | `null` | Keep it `null`. With a value, the server commands fail with `Pid file can only be configured when using daemon mode.` The `--pid-file` option of `swoole:server:start`, `swoole:server:restart`, `swoole:server:stop` and `swoole:server:reload` sets the pid file instead. Its default is `var/swoole.pid` in the project directory. |
| `swoole.http_server.settings.buffer_output_size` | integer greater than 0, in bytes | `2097152` (2 MiB) | Size of the output buffer of the server. Server setting `buffer_output_size`. |
| `swoole.http_server.settings.package_max_length` | integer greater than 0, in bytes | `8388608` (8 MiB) | Largest request that the server accepts, uploaded files included. Server setting `package_max_length`. |
| `swoole.http_server.settings.worker_count` | integer, 0 or more, or `null` | `1` | Number of HTTP workers. Server setting `worker_num`. `null` starts two workers for each CPU core. |
| `swoole.http_server.settings.reactor_count` | integer, 0 or more, or `null` | `1` | Number of reactor threads. Server setting `reactor_num`. `null` starts one reactor thread for each CPU core. |
| `swoole.http_server.settings.worker_max_request` | integer, 0 or more | `0` | Number of requests after which a worker exits and the manager process starts a new one. `0` never restarts a worker. Server setting `max_request`. The bundle refuses a value above `0` when `swoole.task_worker.commands` is set and coroutines are off. [Long-running commands](swoole-task-worker-commands.md#worker_max_request) explains why. |
| `swoole.http_server.settings.worker_max_request_grace` | integer, 0 or more, or `null` | `null` | Spreads out the worker restarts that `worker_max_request` causes, so that the workers do not all restart at once. Each worker exits after `worker_max_request` plus a random number of requests, from 1 to this value. `0` turns the spread off. `null` keeps the default of the extension, half of `worker_max_request` when that is above 10. The option has no effect while `worker_max_request` is `0`. Server setting `max_request_grace`. |
| `swoole.http_server.settings.worker_max_wait_time` | integer greater than 0, in seconds, or `null` | `null` | Time that a worker gets to finish its work after it is told to exit. After that time, the extension kills the worker. Server setting `max_wait_time`. `null` keeps the default of the extension, 3 seconds. |
| `swoole.http_server.settings.dispatch_mode` | enum: `round_robin`, `fixed`, `preemptive`, `ip`, `uid`, or `null` | `null` | How the server picks the worker for a request. Server setting `dispatch_mode`, values 1 to 5 in the order listed. `null` keeps the default of the extension, `fixed`. `fixed` picks the worker from the file descriptor of the connection, so every request on one connection waits for the same worker, even when other workers are idle. `preemptive` picks an idle worker. `round_robin` picks the next worker in turn, busy or not. `ip` and `uid` pick the worker from a hash of the client IP address or of a bound user ID. With `round_robin` and `preemptive`, the extension emits no connect events and no close events. |
| `swoole.http_server.settings.upload_tmp_dir` | string, existing directory | `/tmp` | Directory for uploaded files. Server setting `upload_tmp_dir`. |
| `swoole.http_server.settings.user` | string | none | Operating system user of the worker and task worker processes. Server setting `user`. When it is not set, the processes run as the user that starts the server. |
| `swoole.http_server.settings.group` | string | none | Operating system group of the worker and task worker processes. Server setting `group`. When it is not set, the processes run with the group of the user that starts the server. |
| `swoole.http_server.settings.http_compression` | boolean | `false` | Compresses the responses. Server setting `http_compression`. The extension uses the compression libraries that it is built with. `Response::end()` compresses, but `Response::write()` and `Response::sendfile()` do not. |
| `swoole.http_server.settings.http_compression_level` | integer from 0 to 9 | `4` | Compression level. `1` is the fastest, and `9` gives the smallest output. Server setting `http_compression_level`. |

## Task workers

`swoole.task_worker` configures the task workers. When the configuration has no `swoole.task_worker` key, the
server starts no task workers. [Send Messenger messages to task workers](swoole-task-symfony-messenger-transport.md)
and [Long-running commands in task workers](swoole-task-worker-commands.md) describe what runs in them.

When the server has task workers, the bundle also sets the server setting `task_use_object` to `true`. When
coroutines are on, it sets `task_enable_coroutine` to `true`.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.task_worker.services.reset_handler` | boolean | `true` | Resets the services of the `services_resetter` service before each task that a task worker handles. |
| `swoole.task_worker.settings.worker_count` | integer, `auto` or `null` | `null` | Number of task workers. Server setting `task_worker_num`. `auto` starts one task worker for each CPU core. `null` starts none, unless `commands` is set. Then the number of task workers is the number of entries in `commands`. With a number lower than the number of entries in `commands`, the container build fails. With `auto` or an env placeholder, the server checks the number when it starts, and does not start if it is lower. |
| `swoole.task_worker.commands` | list. Each entry is a command line, or a list of command lines. | `[]` | **Experimental.** Long-running console commands that run in task workers. Each entry takes one task worker. An entry that is a list runs its command lines side by side in one task worker, and needs `swoole.platform.coroutines.enabled`. The container build fails for an empty entry. |

This example runs one command in one task worker, and two commands in a second task worker:

```yaml
swoole:
    task_worker:
        commands:
            - 'messenger:consume default --memory-limit=512M'
            -
                - 'messenger:consume scheduling --memory-limit=170M'
                - 'app:projection:run --memory-limit=170M'
```

## Platform

`swoole.platform` configures logging, the fiber context, step debugging and coroutines.

> [!NOTE]
> When the configuration has no `swoole.platform` key, the bundle does not register the Xdebug handlers, although
> `swoole.platform.xdebug.enabled` defaults to `true`. `platform: ~` is enough to apply the defaults.

### Logging

`swoole.platform.logging` adds the origin of each line to the logs. [Logging context](swoole-logging-context.md)
has the details.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.platform.logging.worker_context` | boolean | `false` | Adds `worker`, `cid` and `command` to the `extra` of every Monolog record. These keys say which worker, which coroutine and which console command wrote the line. It is off by default because it changes how every log line looks. |

### Fiber context

`swoole.platform.fiber_context` turns on the fiber context of OpenSwoole.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.platform.fiber_context.enabled` | enum: `auto`, `off`, `on`. `false` means `off`. | `auto` | `on` sets `use_fiber_context` with `Co::set()` on OpenSwoole when the server starts. On Swoole, `on` makes the server fail to start. Set the ini setting `swoole.enable_fiber_mock=On` instead. `auto` turns the fiber context on with OpenSwoole when the `xdebug`, `pcov`, `blackfire` or `tideways` extension is loaded. Otherwise `auto` leaves it off. `off` leaves it off. |

### Xdebug

`swoole.platform.xdebug` configures step debugging with Xdebug, which is **experimental**. The bundle opens the
debugging sessions from PHP, because Xdebug decides once for each worker process, when the process starts.
[Step debugging](swoole-xdebug.md) describes the setup.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.platform.xdebug.enabled` | boolean | `true` | Registers the handlers that attach a worker to the debugger. The handlers check at runtime whether Xdebug is loaded, and do nothing when it is not. |
| `swoole.platform.xdebug.requests` | enum: `off`, `trigger`, `always` | `trigger` | Which HTTP requests attach their worker. `trigger` attaches for requests that carry `XDEBUG_SESSION` or `XDEBUG_TRIGGER` as a cookie or a query parameter, which a browser debugging extension sets. `always` attaches for every request. `off` attaches for no request. |
| `swoole.platform.xdebug.workers` | boolean | `false` | Attaches every worker, HTTP and task, when it starts. It reaches code that no request runs, such as message handlers, long-running commands and the boot of the worker. Each worker makes a connection attempt to the debugger. |
| `swoole.platform.xdebug.tasks` | boolean | `false` | Attaches a task worker when a task arrives. It reaches message handlers that run over the task transport. It costs nothing while no task arrives. |

### Coroutines

`swoole.platform.coroutines` configures coroutines, which are **alpha** and not ready for production.
[How coroutines work](coroutines.md) explains stateful services, service pools and proxies.
[Set up coroutines](coroutines-setup.md) lists the steps to turn them on. [Doctrine](swoole-doctrine.md) covers the
Doctrine integration.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.platform.coroutines.enabled` | boolean | `false` | Turns coroutines on. The bundle sets the server settings `enable_coroutine`, `task_enable_coroutine` and `hook_flags`, and replaces the stateful services with proxies. Needs the `lisachenko/z-engine` and `symfony/error-handler` packages. Without them, the container build fails. |
| `swoole.platform.coroutines.max_coroutines` | integer from 1 to 100000 | `100000` | Largest number of coroutines in one process. Server setting `max_coroutine`. |
| `swoole.platform.coroutines.max_concurrency` | integer from 1 to 100000, or `null` | `null` | Largest number of requests that one HTTP worker handles at once. The other requests wait for a turn, in the order they arrived. On OpenSwoole, the bundle also sets `max_concurrency` with `Co::set()`, which limits the tasks that a task worker runs at once. HTTP workers lift that limit when they start. Swoole has no such option. `null` sets no limit. |
| `swoole.platform.coroutines.max_queued_requests` | integer from 0 to 100000, or `null` | `null` | Used only when `max_concurrency` is set. Largest number of requests that wait for a turn in one HTTP worker. The worker answers the next request at once with `503` and `Retry-After: 1`. `null` means the value of `max_concurrency`. Each waiting request holds its memory, about 90 KiB on Swoole and 145 KiB on OpenSwoole before the application touches it. |
| `swoole.platform.coroutines.max_service_instances` | integer from 1 to 100000, or `null` | `null` | Largest number of instances of one stateful service in one worker. `null` means the value of `max_concurrency`, or of `max_coroutines` when `max_concurrency` is `null`. The `limit` attribute of the `swoole_bundle.stateful_service` tag overrides it for one service. |
| `swoole.platform.coroutines.max_idle_service_instances` | integer from 0 to 100000, or `null` | `null` | Largest number of instances that a service pool keeps after coroutines give them back. The pool drops the other instances and hands each one to the disposer of its class. The disposer of the bundle closes a DBAL connection. `null` keeps every instance. The `idle_limit` attribute of the `swoole_bundle.stateful_service` tag overrides it for one service. |
| `swoole.platform.coroutines.stateful_services` | list of service IDs | `[]` | Services to replace with proxies, in addition to the services that the bundle detects. The `swoole_bundle.stateful_service` tag does the same for one service. |
| `swoole.platform.coroutines.compile_processors` | list. Each entry is a class name, or a map with `class`, `priority` and `config`. | `[]` | Compile processors that run during the container build, together with the processors of the bundle. They can replace more services with proxies, or tag services. |
| `swoole.platform.coroutines.compile_processors[].class` | string, not empty | none | Class that implements `SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor`. |
| `swoole.platform.coroutines.compile_processors[].priority` | integer | `0` | Processors with a higher priority run first, as Symfony's compiler passes do. The processors of the bundle have priority `0`, so a processor with a positive priority runs before them, and one with priority `0` or less runs after them. Processors of one priority run in the order of the list. |
| `swoole.platform.coroutines.compile_processors[].config` | map | `[]` | Array that the bundle passes to the constructor of the processor. |
| `swoole.platform.coroutines.doctrine_processor_config.global_limit` | integer from 1 to 200, or `null` | `null` | Largest number of instances of each Doctrine DBAL connection in one worker, for connections that `limits` does not name. `null` means the value of `max_service_instances`. An entity manager gets the limit of its connection. |
| `swoole.platform.coroutines.doctrine_processor_config.limits` | map of connection name to integer | `[]` | Largest number of instances of the named DBAL connection in one worker. A connection without an entry gets `global_limit`. |

This example shows the short form and the long form of a compile processor:

```yaml
swoole:
    platform:
        coroutines:
            compile_processors:
                - App\DependencyInjection\FirstProcessor
                - class: App\DependencyInjection\SecondProcessor
                  priority: 10
                  config:
                      some_option: value
```

## Sessions

`swoole.session` sizes the shared-memory table of the session storage of the bundle. [Sessions](swoole-session.md)
describes how to turn the storage on in `framework.session`, and its limits.

| Key | Type and values | Default | Description |
| --- | --- | --- | --- |
| `swoole.session.max_data_bytes` | integer, in bytes | `4096` | Largest size of the serialized data of one session. The storage refuses larger data with `Storage data must not exceed ... bytes`. |
| `swoole.session.max_active_sessions` | integer | `1024` | Number of rows of the table, which is the largest number of sessions at once. The extension rounds the number up to a power of 2. When the table cannot store a session, the storage throws an exception that says `the session table is full`. |
