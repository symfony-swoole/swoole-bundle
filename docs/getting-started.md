# Getting started

The bundle runs your Symfony application on a [Swoole](https://github.com/swoole/swoole-src) or
[OpenSwoole](https://openswoole.com/) HTTP server. The kernel boots once, before the server starts its workers, and
every worker keeps it in memory to serve request after request.

::: tip See it running first
The [demo project](https://github.com/symfony-swoole/swoole-bundle-symfony-demo) starts with `docker compose up`, on
every supported PHP version and extension, with and without coroutines.
:::

## Quick start

1. Install the Swoole or OpenSwoole PHP extension and check the other [requirements](#requirements).

2. Create a Symfony project, unless you have one:

    ```bash
    composer create-project symfony/skeleton project
    cd project
    ```

3. Install the bundle:

    ```bash
    composer require swoole-bundle/swoole-bundle
    ```

    With OpenSwoole, also install its core package:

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

5. Tell Symfony it runs in a long-lived worker. The bundle refuses to boot without `APP_RUNTIME_MODE`, for every
   console command, so set it in `bin/console`, above the line that requires `vendor/autoload_runtime.php`:

    ```php
    $_SERVER['APP_RUNTIME_MODE'] = $_ENV['APP_RUNTIME_MODE'] = 'web=1&worker=1';
    ```

6. Start the server:

    ```bash
    bin/console swoole:server:run
    ```

7. Open http://localhost:9501.

From here, the [configuration reference](configuration-reference.md) lists every setting, and
[console commands](console-commands.md) covers running the server in the background, reloading and stopping it.

::: warning Coroutines are alpha
With `swoole.platform.coroutines.enabled`, a worker handles many requests at once, and services that hold request
state get an instance per coroutine. It is not ready for production: a service the bundle does not know to be
stateful is shared by every coroutine of a worker, and nothing protects your application from the race conditions
that causes. A solution for that is being developed. Read
[additional info for coroutines usage](configuration-reference.md#additional-info-for-coroutines-usage) before turning
them on.
:::

## Requirements

- PHP `>= 8.4 && <= 8.6`, NTS or ZTS on PHP 8.6
- One of the extensions:
    - [OpenSwoole](https://github.com/openswoole/ext-openswoole) `^26.11.1`
    - [Swoole](https://github.com/swoole/swoole-src) `^6.3.0`, on PHP `<= 8.5`, as Swoole does not support PHP 8.6 yet
- Symfony `^7.4 || ^8.1`, tested on 7.4, 8.1 and 8.2. Symfony `^8.1` needs PHP `>= 8.4.1`.

Bug fixes are provided only for the latest version of each extension.

For [hot module reload](hot-module-reload.md) with inotify, the [inotify extension](https://pecl.php.net/package/inotify)
`^3.0.0`. Its `stat` mode needs no extension.

Coroutines also need the FFI extension and [`lisachenko/z-engine`](https://github.com/lisachenko/z-engine).

### Checking the extension's version

```bash
# Swoole, 6.3.0 or later
php -r "echo swoole_version() . \PHP_EOL;"

# OpenSwoole, 26.11.1 or later
php -r "echo OpenSwoole\Util::getVersion() . \PHP_EOL;"
```

### Installing the extension

- **Swoole:** the [installation guide](https://github.com/swoole/swoole-src#%EF%B8%8F-installation) recommends
  [building from source](https://github.com/swoole/swoole-src#2-install-from-source-recommended).
- **OpenSwoole:** the [installation guide](https://github.com/openswoole/ext-openswoole#installation) recommends
  [compiling from source](https://github.com/openswoole/ext-openswoole#2-compile-from-source).

[Docker usage](docker-usage.md#recommended-dockerfile) has a Dockerfile that builds either.

### The JIT and io_uring

Turn on OPcache's tracing JIT, which PHP 8.4 and later ship off: in a Symfony benchmark it took 22% off the CPU a
request costs without coroutines and 12% with them. Build the extension without io_uring unless you have measured that
it helps you. [Performance settings](performance-settings.md) has the settings and the numbers.
