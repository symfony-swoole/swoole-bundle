# Step-debug the server with Xdebug

> [!WARNING]
> Step debugging is **experimental**.

Xdebug cannot start a debugging session on the server by itself. Xdebug decides whether to start a session when
PHP starts a script. On the server, the script is the worker process, not the request. A worker forks, boots the
kernel, and then serves requests for hours without PHP starting again. So `xdebug.start_with_request=trigger`
looks for the `XDEBUG_SESSION` cookie once, at fork time, when there is no request. And
`xdebug.start_with_request=yes` attaches the master process before it forks. With an IDE listening, the master
stays held in that session and the server never finishes starting. The bundle therefore opens sessions from PHP,
with `xdebug_connect_to_client()`, inside a worker, at a moment you choose.

## Before you start

You need the following:

- Xdebug loaded in the PHP that runs the server, with the functions `xdebug_connect_to_client()` and
  `xdebug_is_debugger_active()`. Without them, the bundle attaches nothing.
- An IDE that listens for Xdebug connections, with path mappings from the server's files to your project.

## Turn off Xdebug's own session start

Set these values in the `php.ini` of the server:

```ini
xdebug.mode = debug
xdebug.start_with_request = no
xdebug.start_upon_error = no
```

Set `xdebug.start_upon_error` explicitly. If it is `yes`, every deprecation that the kernel raises while it boots
opens a session. Hundreds of connection attempts in a row can keep the server from starting.

## Choose when sessions open

1. Configure `swoole.platform.xdebug`:

    ```yaml
    # config/packages/swoole.yaml
    swoole:
      platform:
        xdebug:
          requests: trigger   # off, trigger or always. Default: trigger
          workers: false      # attach every worker as it starts. Default: false
          tasks: false        # attach a task worker when a task arrives. Default: false
    ```

2. Restart the server.

The bundle registers its handlers whenever the `swoole.platform` node is present, because
`swoole.platform.xdebug.enabled` defaults to `true`. To remove them, set `swoole.platform.xdebug.enabled` to
`false`. Where the extension is not loaded, each handler costs one `function_exists()` call.

Each setting attaches a different process at a different moment:

| Setting | Attaches | Reaches |
| --- | --- | --- |
| `swoole.platform.xdebug.requests` | The HTTP worker that serves a request | Controllers, and all other code a request runs |
| `swoole.platform.xdebug.workers` | Every worker, HTTP and task, as it starts | The kernel boot, and code that no request runs |
| `swoole.platform.xdebug.tasks` | A task worker, when a task arrives | Message handlers on the task transport |

A worker that is attached stays attached. The first setting that attaches a worker therefore makes the others do
nothing in that worker. For example, with `workers: true`, an HTTP worker is attached before it serves its
first request.

### Debug a request

With `requests: trigger`, a request opens a session when it carries `XDEBUG_SESSION` or `XDEBUG_TRIGGER` as a
cookie or as a query parameter. The bundle does not check the value.

- From a browser, turn on a debugging extension, which sets the `XDEBUG_SESSION` cookie.
- From the command line, add the query parameter:

    ```bash
    curl 'http://localhost:9501/?XDEBUG_TRIGGER=1'
    ```

The session opens before the bundle's other request handlers run. The only exception is the limit of
`swoole.platform.coroutines.max_concurrency`, which runs first when you set it. You can put a breakpoint anywhere
a request reaches, in your code or in the bundle's handlers.

With `requests: always`, every request opens a session, with no trigger. Where no IDE listens, each request then
waits up to `xdebug.connect_timeout_ms` for the connection to fail.

### Debug code that no request runs

Set `workers: true` to reach message handlers, projections, the long-running commands of a task worker, and the
kernel boot. Every worker connects as it starts, before any other start handler runs. A replacement worker
connects again, so the debugger keeps working after a reload, or after a worker restarts because of
`--memory-limit`.

Every worker connects without a trigger. Where no IDE listens, each worker waits up to
`xdebug.connect_timeout_ms` as it starts.

### Debug message handlers on the task transport

Set `tasks: true` to attach a task worker when it receives its first task. An idle task worker does not connect.
The session opens before the task runs, after the bundle resets the services for the task. A breakpoint
therefore sees the task as your application sees it.

There is no trigger for tasks. A task carries your application's payload, not headers or cookies, so the first
task that arrives attaches the worker.

## Run one HTTP worker while you debug

Set `swoole.http_server.settings.worker_count` to `1` while you debug. With several HTTP workers, Swoole chooses
which worker serves a request, so you cannot predict where a breakpoint hits. One worker also sends fewer
connections to your IDE at the same time. PhpStorm accepts one session at a time unless you raise
**Max. simultaneous connections**. A worker that waits in that queue serves nothing.

## If nothing stops at a breakpoint

Do these checks in order:

1. Make sure that the extension is loaded in the server process. `php -m | grep xdebug` checks the command line
   PHP only. The server reads the same `php.ini` only after a restart.
2. With `requests: trigger`, make sure that the request carries the cookie or the query parameter. A request
   without one opens no session.
3. Set `xdebug.log` to a file and read it. Xdebug writes every attempt and its result:
    - `Could not connect` means that nothing listened on the debug port.
    - `Debug client detached: No external connection found` means that your IDE accepted the connection and then
      refused the session. Look for a missing server configuration or a missing path mapping in the IDE.

You do not need to clear the cache when you turn Xdebug on. The bundle checks for the extension at runtime, not
when it compiles the container. A container compiled without Xdebug works in a process that has it.
