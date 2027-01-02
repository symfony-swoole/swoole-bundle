# Swoole Bundle

[![Latest version](https://img.shields.io/packagist/v/swoole-bundle/swoole-bundle)](https://packagist.org/packages/swoole-bundle/swoole-bundle)
[![CircleCI](https://circleci.com/gh/symfony-swoole/swoole-bundle/tree/develop.svg?style=shield)](https://circleci.com/gh/symfony-swoole/swoole-bundle/tree/develop)
[![Code Coverage](https://qlty.sh/gh/symfony-swoole/projects/swoole-bundle/coverage.svg)](https://qlty.sh/gh/symfony-swoole/projects/swoole-bundle)
[![Maintainability](https://qlty.sh/gh/symfony-swoole/projects/swoole-bundle/maintainability.svg)](https://qlty.sh/gh/symfony-swoole/projects/swoole-bundle)
[![MIT License](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

**Run your Symfony application on [Swoole](https://github.com/swoole/swoole-src) or
[OpenSwoole](https://openswoole.com/).** Your kernel boots once, and every request is served from memory by a
long-running HTTP server that you start with a console command. You don't need PHP-FPM, and you don't need a web
server in front of it.

**[Documentation](https://symfony-swoole.github.io/swoole-bundle/)** ·
**[Getting started](https://symfony-swoole.github.io/swoole-bundle/getting-started)** ·
**[Try the demo](#try-the-demo)**

## Why use it

- **Skip the boot on every request.** The kernel boots before the server starts its workers. Each worker keeps your
  application in memory, with the container built and the services ready, and serves request after request.
- **Serve many requests from one worker, with coroutines (alpha).** While one request waits for the database or an
  HTTP call, the same worker serves another. Services that hold request state get an instance per coroutine, so
  most applications run without code changes. Coroutines aren't ready for production yet. Read
  [how coroutines work](https://symfony-swoole.github.io/swoole-bundle/coroutines) to see why, and what's being done
  about it.
- **Run background work without a message broker.** The Messenger transport sends messages to the server's own task
  workers. The messages live only in the server's memory, with no retry, so the transport suits work that you can
  afford to lose. With the experimental
  [commands in task workers](https://symfony-swoole.github.io/swoole-bundle/swoole-task-worker-commands), one server
  also runs your `messenger:consume` consumers, and keeps answering health checks while they work.
- **Take WebSocket connections.** A [WebSocket port](https://symfony-swoole.github.io/swoole-bundle/websocket) beside
  the HTTP server hands connections to your services, a handler per path. The handshake goes through your kernel, so
  your firewalls decide who connects, and the user stays with the connection.
- **Operate it in production.** The bundle gives you:
  - A [liveness endpoint](https://symfony-swoole.github.io/swoole-bundle/swoole-health) that answers from a process
    of its own while every worker is busy.
  - An API server that reloads the workers, shuts the server down and reports metrics.
  - [Access logs](https://symfony-swoole.github.io/swoole-bundle/swoole-access-logs), and the worker, coroutine and
    command [on every log record](https://symfony-swoole.github.io/swoole-bundle/swoole-logging-context).
  - `swoole:server:restart`, which replaces a running server with a new one when you deploy.
- **Keep your development workflow.** `swoole:server:watch` restarts the server when you change a file, and
  [hot module reload](https://symfony-swoole.github.io/swoole-bundle/hot-module-reload) (alpha) reloads the workers.
  [Step debugging with Xdebug](https://symfony-swoole.github.io/swoole-bundle/swoole-xdebug) (experimental) and
  [Blackfire profiling](https://symfony-swoole.github.io/swoole-bundle/swoole-blackfire) work on the server.
- **Make it faster with the JIT.** In a Symfony benchmark on the server, OPcache's tracing JIT took 22% off the CPU time
  of a request without coroutines, and 12% with them. [Tune OPcache, the JIT and io_uring](https://symfony-swoole.github.io/swoole-bundle/performance-settings)
  has the settings and the numbers.

## Try the demo

The [demo application](https://github.com/symfony-swoole/swoole-bundle-symfony-demo) shows every feature in a
Symfony 8.2 application. It needs only Docker:

```bash
git clone https://github.com/symfony-swoole/swoole-bundle-symfony-demo.git
cd swoole-bundle-symfony-demo
docker compose up
```

The first start takes a few minutes, because it compiles the extension. Then open <http://localhost:9501>. Its pages
show the worker that served you, six slow requests on two workers with and without coroutines, a Messenger message
handled by a task worker, shared sessions and the liveness endpoint. The demo runs on every supported PHP version and
extension. [Try the demo application](https://symfony-swoole.github.io/swoole-bundle/demo) walks you through it.

## Quick start

1. Install the bundle. With OpenSwoole, install its core package too:

    ```bash
    composer require swoole-bundle/swoole-bundle
    composer require openswoole/core
    ```

2. Register the bundle in `config/bundles.php`:

    ```php
    return [
        // ...other bundles
        SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\SwooleBundle::class => ['all' => true],
    ];
    ```

3. Tell Symfony that it runs in a long-lived worker. Add this line to `bin/console`, above the line that requires
   `vendor/autoload_runtime.php`:

    ```php
    $_SERVER['APP_RUNTIME_MODE'] = $_ENV['APP_RUNTIME_MODE'] = 'web=1&worker=1';
    ```

4. Start the server, and open <http://localhost:9501>:

    ```bash
    bin/console swoole:server:run
    ```

[Getting started](https://symfony-swoole.github.io/swoole-bundle/getting-started) walks you through each step and
what you should see.

## Requirements

| | Supported versions |
| --- | --- |
| PHP | 8.4, 8.5 and 8.6, NTS or ZTS on 8.6 |
| OpenSwoole | 26.11.1 or later |
| Swoole | 6.3.0 or later, on PHP 8.4 and 8.5. Swoole doesn't support PHP 8.6 yet. |
| Symfony | 7.4, and 8.1 or later. Symfony 8.1 and later need PHP 8.4.1 or later. |

Coroutines also need the FFI extension and [`lisachenko/z-engine`](https://github.com/lisachenko/z-engine). With
Doctrine, they also need [`swoole-bundle/resetter-bundle`](https://github.com/symfony-swoole/resetter-bundle). Hot module
reload in `inotify` mode needs the [inotify extension](https://pecl.php.net/package/inotify). The access log needs
the intl extension.

## Documentation

The [documentation](https://symfony-swoole.github.io/swoole-bundle/) covers:

- [Getting started](https://symfony-swoole.github.io/swoole-bundle/getting-started) and
  [the demo application](https://symfony-swoole.github.io/swoole-bundle/demo).
- Guides: [Docker](https://symfony-swoole.github.io/swoole-bundle/docker-usage),
  [OPcache and the JIT](https://symfony-swoole.github.io/swoole-bundle/performance-settings),
  [Messenger on task workers](https://symfony-swoole.github.io/swoole-bundle/swoole-task-symfony-messenger-transport),
  [sessions](https://symfony-swoole.github.io/swoole-bundle/swoole-session),
  [Doctrine](https://symfony-swoole.github.io/swoole-bundle/swoole-doctrine) and more.
- Coroutines: [how they work](https://symfony-swoole.github.io/swoole-bundle/coroutines) and
  [how to turn them on](https://symfony-swoole.github.io/swoole-bundle/coroutines-setup).
- Reference: [configuration](https://symfony-swoole.github.io/swoole-bundle/configuration-reference) and
  [console commands](https://symfony-swoole.github.io/swoole-bundle/console-commands).

The pages are also in [`docs/`](docs) of this repository.

## Contributing

Contributions are welcome. With Docker and make, `make install test` takes a fresh clone to a passing test suite, on
any supported PHP version and extension. The repository also has a devcontainer for VS Code, PhpStorm and GitHub
Codespaces.

- The [contributing guide](CONTRIBUTING.md) has the details.
- The [architecture overview](https://symfony-swoole.github.io/swoole-bundle/architecture) explains how the bundle is
  put together.
- Issues labelled [good first issue](https://github.com/symfony-swoole/swoole-bundle/labels/good%20first%20issue) are a
  good place to start.
- [Discussions](https://github.com/symfony-swoole/swoole-bundle/discussions) is the place for questions and ideas.

## Sponsors

[<img src="docs/img/blackfire-io.png" width="100" alt="Blackfire.io"/>](https://blackfire.io/)

[Blackfire.io](https://blackfire.io/) sponsors the bundle.

## License

The bundle is released under the [MIT License](LICENSE).
