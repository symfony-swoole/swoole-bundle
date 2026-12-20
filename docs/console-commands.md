# Console commands

The bundle registers nine console commands: eight under `swoole:server:` and one under `swoole:debug:`. It also
changes what Symfony's `debug:container` reports when coroutines are on. See
[`debug:container` and the service pools](#debugcontainer-and-the-service-pools).

To list the commands, run:

```bash
bin/console list swoole
```

## Required environment variable

`SwooleBundle::boot()` throws for every console command of the application when `APP_RUNTIME_MODE` is not set in
`$_SERVER` or `$_ENV`:

```
RuntimeException: APP_RUNTIME_MODE needs to be set either in $_SERVER or $_ENV.
For usual cases the configured value should be 'web=1&worker=1' for this bundle to work properly.
```

Set it in `bin/console` and `public/index.php`, before the kernel is created:

```php
$_SERVER['APP_RUNTIME_MODE'] = $_ENV['APP_RUNTIME_MODE'] = 'web=1&worker=1';
```

Symfony resolves `kernel.runtime_mode` from this variable. `worker=1` tells Symfony that it runs in a long-lived
process. See [getting started](getting-started.md).

## Commands at a glance

| Command | What it does | Needs |
| --- | --- | --- |
| [`swoole:server:run`](#swooleserverrun) | Runs the server in the foreground | |
| [`swoole:server:start`](#swooleserverstart) | Runs the server in the background | A writable pid file |
| [`swoole:server:stop`](#swooleserverstop) | Stops a server that runs in the background | The pid file |
| [`swoole:server:reload`](#swooleserverreload) | Restarts the workers of a server that runs in the background | The pid file |
| [`swoole:server:restart`](#swooleserverrestart) | Replaces a server that runs in the background with a new one | A writable pid file, `ext-posix` |
| [`swoole:server:status`](#swooleserverstatus) | Prints the status and metrics of a running server | The API server |
| [`swoole:server:profile`](#swooleserverprofile) | Serves a fixed number of requests, then stops | |
| [`swoole:server:watch`](#swooleserverwatch) | Runs the server and restarts it when a file changes | |
| [`swoole:debug:service-pools`](#swooledebugservice-pools) | Lists the services pooled per coroutine | Coroutines on |

Each command below has the same layout: what it does, its usage, its arguments and options with their defaults,
an example, and notes.

## Server options

The commands `swoole:server:run`, `swoole:server:start`, `swoole:server:restart` and `swoole:server:profile` take
these options. Each option overrides the configured value for one run. The values you leave out come from your
configuration. See the [configuration reference](configuration-reference.md).

| Option | Default | Description |
| --- | --- | --- |
| `--host` | `swoole.http_server.host` | The host to bind to. `0.0.0.0` binds to every host. |
| `--port` | `swoole.http_server.port` | The port to listen on. `0` picks a free port. |
| `-s`, `--serve-static` | Off | Serves static files from the public directory. |
| `--public-dir` | The configured public directory, else `%kernel.project_dir%/public` | The directory to serve static files from. |
| `--trusted-hosts` | `swoole.http_server.trusted_hosts` | The trusted hosts, comma-separated or with the option repeated. |
| `--trusted-proxies` | `swoole.http_server.trusted_proxies` | The trusted proxies, comma-separated or with the option repeated. |
| `--api` | Off | Turns on the API server. |
| `--api-port` | `swoole.http_server.api.port` | The port of the API server. |

The API server listens on `0.0.0.0` when you start it with these commands. They ignore
`swoole.http_server.api.host`.

The three ways to write a list mean the same thing:

```bash
bin/console swoole:server:run --trusted-proxies=10.0.0.1,10.0.0.2
bin/console swoole:server:run --trusted-proxies=10.0.0.1 --trusted-proxies=10.0.0.2
bin/console swoole:server:run --trusted-proxies=10.0.0.1,10.0.0.2 --trusted-proxies=10.0.0.3
```

A `*` among the proxies trusts every proxy, and the startup table shows `*` alone. The `*` takes effect only when
`swoole.http_server.services.trust_all_proxies_handler` is `true`.

> [!WARNING]
> With coroutines, do not trust every proxy with `*`. Use Symfony's `framework.trusted_proxies` instead. With
> `*`, the bundle's `TrustAllProxiesRequestHandler` calls `Request::setTrustedProxies()` on every request. Those
> values are static properties of the process, so concurrent coroutines overwrite each other's values.
> Symfony sets `framework.trusted_proxies` once, when the container is built.

These four commands turn off Symfony's own handling of POSIX signals with
`Application::setSignalsToDispatchEvent()`. Swoole installs its own signal handlers. `ConsoleSignalEvent`
listeners therefore do not run for these commands.

## Run the server

### `swoole:server:run`

Runs the server in the foreground and blocks until the server stops. Use it as the `CMD` of a container, so that
the orchestrator supervises the server process and sees its exit status and its output.

```
bin/console swoole:server:run [options]
```

| Argument or option | Default | Description |
| --- | --- | --- |
| The [server options](#server-options) | | |

```bash
bin/console swoole:server:run --host=0.0.0.0 --port=9501 --serve-static
```

On startup, the command prints the address it listens on, the address of the API server if there is one, and a
table of the resolved configuration. The table shows the following: the extension, the environment, debug mode,
`user:group`, the running mode, coroutines, the fiber context, the counts of workers, task workers and reactors,
`worker_max_request` and its grace, the memory limit, and the trusted hosts and proxies. When they apply, it
also shows the public directory, the compression settings and the upload directory. The table shows what the
server resolved, not what the configuration file asked for.

The command exits with status 1 when a task worker could not run its long-running commands and stopped the
server. Otherwise it exits with status 0.

To stop the server, press `Ctrl+C`.

### `swoole:server:start`

Runs the same server in the background. The command writes a pid file, which `swoole:server:stop`,
`swoole:server:reload` and `swoole:server:restart` use to find the server.

```
bin/console swoole:server:start [--pid-file=PID-FILE] [options]
```

| Argument or option | Default | Description |
| --- | --- | --- |
| `--pid-file` | `%kernel.project_dir%/var/swoole.pid` | The pid file to write. |
| The [server options](#server-options) | | |

```bash
bin/console swoole:server:start --pid-file=var/swoole.pid
```

The command fails before it starts the server if it cannot create the pid file or cannot write to it. It reports
`Could not access pid file` or `Could not create pid file`.

If the pid file names a live process, the command reports that a server is already running and exits with
status 1.

`--pid-file` always has a value, so the command never uses `swoole.http_server.settings.pid_file`.

### `swoole:server:stop`

Stops a server that runs in the background.

```
bin/console swoole:server:stop [--pid-file=PID-FILE] [--no-delay]
```

| Argument or option | Default | Description |
| --- | --- | --- |
| `--pid-file` | `%kernel.project_dir%/var/swoole.pid` | The pid file to read the master process id from. |
| `--no-delay` | Off | Kills the server at once, without the graceful shutdown. |

```bash
bin/console swoole:server:stop
bin/console swoole:server:stop --no-delay
```

The command sends `SIGTERM` to the master process. It waits up to 10 seconds
(`HttpServer::GRACEFUL_SHUTDOWN_TIMEOUT_SECONDS`) for the server's processes to stop, and then sends `SIGKILL` to
those still running. With `--no-delay`, it sends `SIGKILL` at once. `SIGKILL` goes to the master and to every
process below it, which the command reads from `/proc` before it sends anything: in the `reactor` running mode
the workers would otherwise outlive a killed master and keep the port. Without `/proc` or the `posix` extension,
the command signals the master alone.

If no live process has the pid in the pid file, the command prints `Swoole HTTP Server has not been running.` and
exits with status 1.

The command reads only the pid file of `--pid-file`, never `swoole.http_server.settings.pid_file`. To stop a
`swoole:server:run` that writes a pid file of its own, pass that path with `--pid-file`.

### `swoole:server:reload`

Restarts the workers of a server that runs in the background. The server keeps its listening socket.

```
bin/console swoole:server:reload [--pid-file=PID-FILE]
```

| Argument or option | Default | Description |
| --- | --- | --- |
| `--pid-file` | `%kernel.project_dir%/var/swoole.pid` | The pid file to read the master process id from. |

```bash
bin/console swoole:server:reload
```

The command sends `SIGUSR1` to the master process. It follows the same pid file rules as
[`swoole:server:stop`](#swooleserverstop).

A reload applies only to files that the server did not load before it started its workers. A worker is forked
from the master, so it already holds every class the master loaded, and PHP cannot declare a class again. To
apply every change in local development, use [`swoole:server:watch`](#swooleserverwatch), which restarts the
whole server. To deploy a new release, use [`swoole:server:restart`](#swooleserverrestart).

### `swoole:server:restart`

Replaces a server that runs in the background with a new server, started from the code of the `bin/console` that
runs the command. Use it to deploy a new release.

```
bin/console swoole:server:restart [--pid-file=PID-FILE] [--stop-timeout=STOP-TIMEOUT] [options]
```

| Argument or option | Default | Description |
| --- | --- | --- |
| `--pid-file` | `%kernel.project_dir%/var/swoole.pid` | The pid file of the running server, and of the new server. |
| `--stop-timeout` | `15` | The seconds the running server gets to stop before the command kills it. Must be greater than 0. |
| The [server options](#server-options) | | |

```bash
bin/console swoole:server:restart --pid-file=/srv/app/shared/var/swoole.pid
bin/console swoole:server:restart --pid-file=/srv/app/shared/var/swoole.pid --stop-timeout=30
```

A reload cannot deploy a new release. Its workers are forked from the master that already runs, from the
directory the master started in. After a deploy that switches a `current` symlink to a new release, that
directory is still the old release.

The command works in this order:

1. **Check.** The command boots the kernel of the new release and resolves the server configuration from the
   options. It checks that `ext-posix` is loaded, and that it can write the pid file or the pid file's directory.
   If any of this fails, the command fails and the running server keeps serving.
2. **Stop.** The command sends the running server the same `SIGTERM` as `swoole:server:stop`. The master, the
   manager and the workers get `--stop-timeout` seconds to exit. The command kills the processes that are still
   running after that, and warns you to raise `--stop-timeout` above `worker_max_wait_time`.
3. **Start.** The command starts the new server in the background, as `swoole:server:start` does.

If no server runs, the command skips the stop and starts a server.

The port is closed between the stop and the start. The new server binds the port when it is created, and it can
do that only after the old server is gone. The server refuses connections for that time. Whether a request in
flight finishes depends on the extension. OpenSwoole lets it finish within `worker_max_wait_time`. On Swoole 6.3,
its connection was seen reset.

The check does not catch everything. If the start fails after the stop, nothing serves until you fix the cause.
For example, another process can hold the port, or a service can throw while the server boots. A syntax error
in a class that only a request loads also passes the check, because the command loads only what booting needs.

The command takes only the options you give it. It does not copy the options of the server it replaces, so pass
the options that server was started with.

> [!IMPORTANT]
> Keep the pid file outside the release directory. The default `--pid-file` is under `%kernel.project_dir%`, so
> each release has its own pid file. Run from a new release, the command finds no running server, and the start
> fails on the port that the old server still holds. Point `--pid-file` at a directory that every release
> shares. Pass the same path to `swoole:server:start`, `swoole:server:stop` and `swoole:server:reload`.

On Linux, the command reads the server's processes from `/proc`. Without `/proc`, it knows only the master
process from the pid file, and it waits for that process alone.

## Inspect and profile the server

### `swoole:server:status`

Prints the status and the metrics of a running server. The command asks the server through the API server, so
the API server must be on. Turn it on with `--api` when you start the server, or with
`swoole.http_server.api.enabled`.

```
bin/console swoole:server:status [--api-host=API-HOST] [--api-port=API-PORT]
```

| Argument or option | Default | Description |
| --- | --- | --- |
| `--api-host` | `swoole.http_server.api.host` | The host the API server listens on. |
| `--api-port` | `swoole.http_server.api.port` | The port the API server listens on. |

```bash
bin/console swoole:server:status --api-host=localhost --api-port=9200
```

The command fetches the status and the metrics in two coroutines at the same time, and prints two tables:

- **Status:** the host, the port, the running mode, the pids of the master and the manager, the id and pid of
  the worker that answered, and every additional listener.
- **Metrics:** requests served, uptime, active, accepted and closed connections, total, active and idle
  workers, running coroutines, and tasks in the queue. Where the extension reports it, the table also shows the
  event loop lag: current, maximum and average.

If nothing answers on the API socket, the command prints
`An error occurred while connecting to the API Server. Please verify configuration.` and exits with status 1.
The usual cause is an API server that was never turned on.

### `swoole:server:profile`

Runs the server in the foreground, serves the given number of requests, and stops. A profiler that writes its
output when the process ends needs a process that ends by itself, which `swoole:server:run` never does.

```
bin/console swoole:server:profile [options] [--] <requests>
```

| Argument or option | Default | Description |
| --- | --- | --- |
| `requests` | Required | The number of requests to serve, counted over all workers. `0` serves without a limit. |
| The [server options](#server-options) | | |

```bash
bin/console swoole:server:profile 1000
```

The startup table has an extra row, `request_limit`, which shows `-1` when there is no limit. The command prints
a message after the first response and another when it reaches the limit.

The command exits with status 1 when a task worker could not run its long-running commands and stopped the
server.

The server of this command does not get the Blackfire and Tideways integrations. See
[profile and monitor requests](swoole-blackfire.md).

## Develop locally

### `swoole:server:watch`

Runs `swoole:server:run` as a child process and restarts it when a watched file changes. Use it for local
development.

```
bin/console swoole:server:watch [--path=PATH]... [--interval=INTERVAL] [--stop-timeout=STOP-TIMEOUT] [--console=CONSOLE] [--] [<server-args>...]
```

| Argument or option | Default | Description |
| --- | --- | --- |
| `server-args` | None | Arguments for `swoole:server:run`, after `--`. The command passes them on every restart. |
| `--path` | `src` and `config` | A directory to watch, relative to the project directory. Repeat the option for more directories. |
| `--interval` | `1000` | The poll interval in milliseconds. Values below `100` become `100`. |
| `--stop-timeout` | `15` | The seconds the server gets to stop before the command kills it. Values below `1` become `1`. |
| `--console` | `bin/console` | The console that starts the server, absolute or relative to the project directory. |

```bash
bin/console swoole:server:watch --path=src --path=config --path=templates --interval=500
bin/console swoole:server:watch -- --host=0.0.0.0 --port=9501 --api
```

The command polls the files and needs no extension, so it works in Docker and on macOS. When files change, it
runs `php -l` on the changed PHP files first. If one has a syntax error, the command keeps the running server up
and restarts it after you fix the file.

Each restart stops the whole server and starts a new one. A [reload](#swooleserverreload) cannot apply most
changes. If a change makes the compiled container stale, the command also deletes the cache directory before the
restart.

The command also restarts the server when the server exits by itself. If the server fails to stay up for one
poll interval more than 30 times in a row, the command gives up and exits.

Raise `--stop-timeout` above `swoole.http_server.settings.worker_max_wait_time` if you raise that setting.
Otherwise the command kills workers in the middle of a request, and they can keep the port open.

For which file types count as a change, see [develop in a container](docker-usage.md#develop-in-a-container).

## Debug the service pools

### `swoole:debug:service-pools`

Lists the services that `StatefulServicesPass` replaced with a pooled proxy. Each coroutine gets its own instance
of such a service instead of sharing one.

```
bin/console swoole:debug:service-pools [--filter=FILTER]
```

| Argument or option | Default | Description |
| --- | --- | --- |
| `--filter` | None | Lists only the service ids that contain this string. |

```bash
bin/console swoole:debug:service-pools
bin/console swoole:debug:service-pools --filter=twig
```

```console
Swoole service pools
====================

Container instantiation (5)
---------------------------

 One instance per coroutine, built by the container and handed out by DiServicePool.

 * data_collector.twig
 * twig
 * twig.form.engine
 * twig.form.renderer
 * twig.profile

Unmanaged factory instantiation (0)
-----------------------------------

 One instance per coroutine of whatever the factory below builds, handed out by a
 UnmanagedFactoryServicePool per factory method, registered on the first call through
 UnmanagedFactoryInstantiator.

 none
```

The two sections are two ways to get an instance, not two kinds of service:

- **Container instantiation:** the pool asks the container for the service. This covers the following services:
    - Services tagged `kernel.reset`, unless every such tag has `on_shutdown: only`. Symfony 8.2 runs such a
      reset method only on shutdown.
    - Services tagged `swoole_bundle.stateful_service`
    - Data collectors
    - Services listed in `swoole.platform.coroutines.stateful_services`
    - The services that the bundle always pools
- **Unmanaged factory instantiation:** the service is a factory, and its products need pooling. The container
  never sees those products. The factory is tagged `swoole_bundle.unmanaged_factory`. The bundle intercepts its
  factory methods, and creates a pool for each factory method the first time it is called.

With coroutines off, the command prints a warning and lists nothing, because the bundle replaced no service.

The command reads the container that the application runs. It works in any environment and needs no rebuild, so
you can use it in production, where `debug:container` has no dump to read.

## `debug:container` and the service pools

Symfony's `debug:container` shows the pooled services too. The bundle's `DebugContainerRedumpPass` makes this
work. Without it, a debug kernel reports a container in which no service is pooled.

In a debug kernel, `debug:container` does not read the container that runs. It reads the XML dump, and the
`.ser` file next to it, that FrameworkBundle writes to `%debug.container.dump%`. FrameworkBundle writes the dump
from a `before removing` compiler pass at priority **-255**. `StatefulServicesPass` runs in the same stage at
**-10000**, because it must see the definitions after every other pass. The dump therefore showed the container
before any service was replaced. A kernel without debug has no dump, so `BuildDebugContainerTrait` rebuilds the
container, and `StatefulServicesPass` runs with the rest.

`DebugContainerRedumpPass` runs at **-20000**, after `StatefulServicesPass`. It gives the container back to
FrameworkBundle's dumper, so the dump describes what was compiled. With coroutines off, it does nothing, because
the first dump is already correct.

The commands below then show the pools:

```bash
# The replaced original, and the pool next to it
bin/console debug:container twig.swoole_coop.wrapped
bin/console debug:container twig.swoole_coop.service_pool

# Every unmanaged factory, with the arguments the pass resolved for it
bin/console debug:container --tag=swoole_bundle.unmanaged_factory
```

```console
Symfony Container Services Tagged with "swoole_bundle.unmanaged_factory" Tag
===========================================================================

 Service ID                            factoryMethod    returnType              limit  resetter
 App\Service\RepositoryFactory         newInstance      App\InMemoryRepository  15     repository_resetter
 messenger.transport.doctrine.factory  createTransport  DoctrineTransport
```

`MessengerProcessor` tags `messenger.transport.doctrine.factory` while `StatefulServicesPass` runs. Before the
second dump, this factory was missing from the list, while factories tagged in the application configuration
were in it.

Each pooled service has three ids:

| Id | What it is |
| --- | --- |
| `<id>` | The proxy that every service depending on `<id>` gets |
| `<id>.swoole_coop.wrapped` | The original definition, made public so that the pool can build instances by id |
| `<id>.swoole_coop.service_pool` | The `DiServicePool` that holds the instances, one for each coroutine |

`<id>.swoole_coop.wrapped_factory` is the unmanaged factory equivalent of `<id>.swoole_coop.wrapped`. It keeps the
visibility of the original factory. A private factory is therefore listed among the removed ids of the container,
not among its service ids.

Use `swoole:debug:service-pools` for a list of what is pooled, and `debug:container` for the details of one entry.

## Long-running commands in task workers

The server can run `messenger:consume` and other long-running commands in its task workers, instead of in
separate containers. You set this up in `swoole.task_worker.commands`, not with a console command. The feature
is **experimental**. See [long-running commands in task workers](swoole-task-worker-commands.md).
