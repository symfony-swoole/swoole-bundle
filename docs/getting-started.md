# Getting started

In this tutorial you install the bundle in a Symfony application and serve it from a Swoole server. At the end, your
application answers on <http://localhost:9501> from a server that keeps it in memory between requests.

> [!TIP]
> To see the bundle running before you install anything, [try the demo application](demo.md). It needs only Docker.

## Requirements

You need:

- PHP 8.4, 8.5 or 8.6. On PHP 8.6, both NTS and ZTS builds work.
- One of the two extensions:
    - [OpenSwoole](https://github.com/openswoole/ext-openswoole) 26.11.1 or later.
    - [Swoole](https://github.com/swoole/swoole-src) 6.3.0 or later, on PHP 8.4 or 8.5. Swoole doesn't support
      PHP 8.6 yet.
- Symfony 7.4, or Symfony 8.1 or later. Symfony 8.1 and later need PHP 8.4.1 or later.

Bug fixes go into the latest version of each extension only.

Some features need more:

- [Hot module reload](hot-module-reload.md) in `inotify` mode needs the
  [inotify extension](https://pecl.php.net/package/inotify) 3.0.0 or later. Its `stat` mode needs no extension.
- [Coroutines](coroutines.md) need the FFI extension and [`lisachenko/z-engine`](https://github.com/lisachenko/z-engine).
  In an application that uses Doctrine, coroutines also need
  [`swoole-bundle/resetter-bundle`](swoole-doctrine.md#use-doctrine-with-coroutines).

### Check the extension

Run the command for your extension:

```bash
# Swoole
php -r "echo swoole_version() . \PHP_EOL;"

# OpenSwoole
php -r "echo OpenSwoole\Util::getVersion() . \PHP_EOL;"
```

The command prints the version, for example `26.11.1`. If PHP reports an undefined function or class, the extension
isn't installed. The [Swoole installation guide](https://github.com/swoole/swoole-src#%EF%B8%8F-installation) and the
[OpenSwoole installation guide](https://github.com/openswoole/ext-openswoole#installation) recommend building from
source. [Run the server in Docker](docker-usage.md#build-a-production-image) has a Dockerfile that builds either one.

## Install the bundle

1. If you don't have a Symfony application yet, create one:

    ```bash
    composer create-project symfony/skeleton project
    cd project
    ```

2. Install the bundle:

    ```bash
    composer require swoole-bundle/swoole-bundle
    ```

3. If you use OpenSwoole, install its core package too:

    ```bash
    composer require openswoole/core
    ```

4. Register the bundle in `config/bundles.php`:

    ```php
    return [
        // ...other bundles
        SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\SwooleBundle::class => ['all' => true],
    ];
    ```

5. Tell Symfony that it runs in a long-lived worker. Add this line to `bin/console`, above the line that requires
   `vendor/autoload_runtime.php`:

    ```php
    $_SERVER['APP_RUNTIME_MODE'] = $_ENV['APP_RUNTIME_MODE'] = 'web=1&worker=1';
    ```

    The bundle refuses to boot without `APP_RUNTIME_MODE`, in every console command.

## Start the server

1. Start the server:

    ```bash
    bin/console swoole:server:run
    ```

    The command prints this line, followed by a table of the server's settings:

    ```
    [OK] Swoole HTTP Server started on http://0.0.0.0:9501
    ```

2. Open <http://localhost:9501>. Your application answers. A new skeleton has no routes yet, so in the `dev`
   environment it answers with Symfony's welcome page.

3. Stop the server with <kbd>Ctrl</kbd>+<kbd>C</kbd>.

## What changed

PHP-FPM starts your application for every request. The server starts it once. Your kernel boots before the server
starts its workers, and every worker keeps the booted application in memory to serve request after request. Your
application no longer pays for the boot on every request. A service also keeps its state from one request to the
next. [Architecture](architecture.md#state-between-requests) explains what that means for your code.

## Next steps

- [Configuration reference](configuration-reference.md) lists every setting, such as the port and the number of
  workers.
- [Console commands](console-commands.md) covers running the server in the background, reloading it and stopping it.
- [Run the server in Docker](docker-usage.md) builds an image for production.
- [Tune OPcache, the JIT and io_uring](performance-settings.md) turns on the settings that make the server faster.
- [How coroutines work](coroutines.md) explains how one worker serves many requests at the same time, and why that
  feature is still alpha.
