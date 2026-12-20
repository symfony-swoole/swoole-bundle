# Try the demo application

In this tutorial you run the bundle's demo: a Symfony 8.2 application that a Swoole server serves without PHP-FPM
or a web server in front. You start it with one command, and then watch each feature of the bundle at work in your
browser.

You need [Docker](https://docs.docker.com/get-docker/) with Compose. PHP, the extension and Composer run in the
container.

## Start the demo

1. Clone the repository:

    ```bash
    git clone https://github.com/symfony-swoole/swoole-bundle-symfony-demo.git
    cd swoole-bundle-symfony-demo
    ```

2. Start it:

    ```bash
    docker compose up
    ```

    The first start compiles the extension and installs the dependencies. It takes a few minutes. The server is
    ready when the log shows `Swoole HTTP Server started on http://0.0.0.0:9501`.

3. Open <http://localhost:9501>.

    The page shows the PHP version, the extension, and the worker that served you. It also shows how many requests
    that worker has served. Reload the page a few times, and the count grows: the worker keeps the application in
    memory between requests.

The demo restarts the server when you change a file in `src/` or `config/`.

## See each feature at work

Each page of the demo shows one feature of the bundle:

| Page | What you see |
| --- | --- |
| [`/`](http://localhost:9501/) | The PHP version, the extension and the worker that served you, and how many requests that worker has served. |
| [`/concurrency`](http://localhost:9501/concurrency) | Six requests that wait one second each, sent at the same time. They take three seconds on two workers, and one second with coroutines. |
| [`/stateful`](http://localhost:9501/stateful) | What goes wrong when one worker serves several requests at the same time and a service keeps state. |
| [`/messenger`](http://localhost:9501/messenger) | A Symfony Messenger message that a task worker handles after the response is sent. |
| [`/session`](http://localhost:9501/session) | A session in shared memory that every worker reads. |
| [`:9300/healthz`](http://localhost:9300/healthz) | The liveness endpoint, which answers even while every worker is busy. |
| [`:9200/api/server`](http://localhost:9200/api/server) | The API server, with the server's settings and metrics. The demo turns it on in the `dev` environment only. |

## Turn on coroutines

The `coroutines` environment runs every request in a coroutine of its own. One worker then serves several requests
at the same time while they wait for I/O.

1. Stop the demo with <kbd>Ctrl</kbd>+<kbd>C</kbd>.
2. Start it in the `coroutines` environment:

    ```bash
    APP_ENV=coroutines docker compose up
    ```

3. Open [`/concurrency`](http://localhost:9501/concurrency) again. The six requests now take about one second.
4. Open [`/stateful`](http://localhost:9501/stateful). It shows what a stateful service that the bundle doesn't know
   about does when requests share a worker.

> [!WARNING]
> Coroutines are alpha and not ready for production. [How coroutines work](coroutines.md) explains why.

## Try another PHP version or extension

The demo runs on every PHP version and extension that the bundle supports. Each combination has an env file in
`docker/env` of the demo. Pass the env file to Compose:

```bash
docker compose --env-file docker/env/php8.5-swoole.env up
```

These combinations are available:

| | OpenSwoole 26.11 | Swoole 6.3 |
| --- | --- | --- |
| PHP 8.4 | `php8.4-openswoole` (the default) | `php8.4-swoole` |
| PHP 8.5 | `php8.5-openswoole` | `php8.5-swoole` |
| PHP 8.6 NTS | `php8.6-openswoole` | Swoole doesn't support PHP 8.6 yet. |
| PHP 8.6 ZTS | `php8.6-zts-openswoole` | Swoole doesn't support PHP 8.6 yet. |

Each combination gets its own image and its own volumes for `vendor/` and `var/`. Switching back to a combination
that you already ran starts in seconds.

## Run the production image

The production image contains the dependencies and a warmed cache. It runs no Composer at start and mounts nothing:

```bash
docker compose --profile prod up --build prod
```

To run it with coroutines, set `PROD_APP_ENV`:

```bash
PROD_APP_ENV=coroutines docker compose --profile prod up --build prod
```

Every image of the demo runs with OPcache's tracing JIT on. The footer of each page says whether the JIT runs.
[Tune OPcache, the JIT and io_uring](performance-settings.md) explains the settings.

## Check that it works

The demo's `bin/smoke-test` script checks a running server over HTTP. It requests every page, checks that the
session is shared between workers, and checks that the concurrency and stateful pages behave the way the
environment promises. It needs only `curl`:

```bash
bin/smoke-test
```

## Next steps

- [Getting started](getting-started.md) installs the bundle in your own application.
- The [demo's wiki](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/wiki) explains how the demo is
  built: its environments, its Dockerfile, and how a Swoole server runs Symfony.
- If the demo doesn't run for you,
  [open an issue in the demo's repository](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/issues). Name
  the combination you used, and attach the output of `docker compose logs`.
