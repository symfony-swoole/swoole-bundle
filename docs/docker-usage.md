# Run the server in Docker

This guide shows you how to run the server in a container: how to send its logs to the container's output, how to
build a production image, and how to develop with the source mounted into a container. The
[demo project](demo.md) does all three, and you can copy from it.

## Send the logs to the container's output

A container is ephemeral, so don't keep logs in files inside it. Send them to `stdout` or `stderr`, where Docker
collects them, or stream them to a log service.

### Send the application logs

The bundle logs through Monolog. Install the Monolog bundle if your application does not have it yet:

```bash
composer require symfony/monolog-bundle
```

Then point the Monolog handlers at the output streams. The demo sends the application logs to `stderr` and the
access logs to `stdout`. See its
[`config/packages/monolog.yaml`](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/blob/master/config/packages/monolog.yaml).

> [!NOTE]
> The Symfony profiler shows the logs of a request only when `APP_RUNTIME_MODE` contains `web=1`. The value
> `web=1&worker=1`, which the bundle requires (see [getting started](getting-started.md)), contains it.

### Send the log of the extension

The extension writes its own log to `swoole.http_server.settings.log_file`. By default, this is a file in
`%kernel.logs_dir%`. Point it at the container's `stderr` instead:

```yaml
swoole:
    http_server:
        settings:
            log_file: /proc/self/fd/2
```

The demo does the same in its
[`config/packages/swoole.yaml`](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/blob/master/config/packages/swoole.yaml).

## Build a production image

The demo's [`Dockerfile`](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/blob/master/Dockerfile)
builds a production image for every PHP version and extension that the bundle supports, and its CI checks each of
them. The wiki page
[Building your own image](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/wiki/Building-your-own-image)
explains every stage.

Follow these rules in your own `Dockerfile`:

- **Compile the extensions in a stage of their own.** Copy only `/usr/local/lib/php/extensions/` and
  `/usr/local/etc/php/conf.d/` into the final image, so that no compiler ships with it.
- **Build the extension from its git tag** with `phpize && ./configure && make`. Install `openssl-dev` first,
  because Swoole 6 needs it to configure. Install other extensions with [PIE](https://github.com/php/pie), because
  the `php:8.6` images no longer ship `pecl`.
- **Turn on OPcache for the CLI and the tracing JIT.** The server is a CLI process, and PHP 8.4 and later ship the
  JIT off. Build without io_uring unless you have measured that it helps. See
  [Tune OPcache, the JIT and io_uring](performance-settings.md).
- **Install the dependencies before you copy the source,** so that a change in the code does not install them
  again. Then dump an authoritative class map, run `composer dump-env prod`, and warm the cache at build time.
- **Resolve `composer.lock` with the extension that the image builds.** The bundle requires
  `upscale/ext-openswoole` and `upscale/ext-swoole`, and the installed extension satisfies them. A lock resolved
  with one extension does not install where only the other extension is.
- **Run as an unprivileged user, with `bin/console swoole:server:run` as the command of the container.** The
  server then runs in the foreground, and the orchestrator supervises the server itself.

This `Dockerfile` follows the rules. It builds OpenSwoole by default:

```dockerfile
ARG PHP_TAG="8.4-cli-alpine3.25"

FROM php:${PHP_TAG} AS extensions
RUN apk add --no-cache $PHPIZE_DEPS linux-headers git openssl-dev
# for Swoole, on PHP 8.4 or 8.5 only: swoole/swoole-src, v6.3.1, swoole
ARG SWOOLE_REPOSITORY="openswoole/ext-openswoole"
ARG SWOOLE_VERSION="v26.11.1"
ARG SWOOLE_EXTENSION="openswoole"
RUN git clone --depth 1 --branch "${SWOOLE_VERSION}" "https://github.com/${SWOOLE_REPOSITORY}.git" /tmp/swoole && \
    cd /tmp/swoole && phpize && ./configure && make -j"$(nproc)" && make install && \
    docker-php-ext-enable "${SWOOLE_EXTENSION}" && \
    docker-php-ext-install pcntl && \
    if ! php -m | grep -qi '^zend opcache$'; then docker-php-ext-install opcache; fi

FROM php:${PHP_TAG} AS base
RUN apk add --no-cache libstdc++ && adduser -u 1000 -S -D app && mkdir /app && chown app /app
COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
RUN printf '%s\n' opcache.enable_cli=1 opcache.jit=tracing opcache.jit_buffer_size=64M \
        > /usr/local/etc/php/conf.d/zz-opcache.ini
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app

FROM base AS vendor
USER app
COPY --chown=app composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress
COPY --chown=app . ./
RUN composer dump-autoload --no-dev --classmap-authoritative && \
    composer dump-env prod && \
    APP_ENV=prod bin/console cache:warmup

FROM base AS app
USER app
COPY --from=vendor --chown=app /app ./
CMD ["bin/console", "swoole:server:run"]
```

Adapt it to your application:

- **To build Swoole instead of OpenSwoole,** set the three `SWOOLE_*` build arguments to the values in the comment.
  Swoole does not support PHP 8.6 yet. On PHP 8.6, build OpenSwoole.
- **To build for PHP 8.6,** use the tag `8.6-nts-alpine3.25` or `8.6-zts-alpine3.25`. The `php:8.6` images are
  ZTS unless the tag says `nts`.
- **If you run coroutines,** also build the `ffi` extension, because `lisachenko/z-engine` calls into the engine
  through FFI. It needs `libffi-dev` in the `extensions` stage and `libffi` in the `base` stage. The demo also sets
  `ffi.enable=1`. Raise the JIT's limits as
  [Raise the JIT's limits with coroutines](performance-settings.md#raise-the-jits-limits-with-coroutines) explains,
  and on arm64, warm the cache with `php -d opcache.jit=disable bin/console cache:warmup`.

To check a running container from the orchestrator, turn on the [liveness endpoint](swoole-health.md) and point
the liveness probe at it.

## Develop in a container

To develop in a container, mount your source into it and run `swoole:server:watch` as its command:

```dockerfile
CMD ["bin/console", "swoole:server:watch"]
```

`swoole:server:watch` starts `swoole:server:run` as a child process. When a watched file changes, it restarts the
whole server, so every change takes effect. It works in this way:

- It watches `src` and `config` by default. It reacts to `.php` files that you add, delete or edit, and to
  configuration files: `.yaml`, `.yml`, `.xml`, `.env`, `.neon`, `.ini`, and any file under a `config/` directory.
- It polls the modification times of the files, once a second by default. It needs no `inotify` extension, so it
  works on Docker bind mounts and on macOS.
- Before it restarts, it runs `php -l` on each added or changed `.php` file. If one has a syntax error, it keeps the
  running server up and waits until you save a fixed file.
- It passes `APP_ENV` and `APP_DEBUG` to the server, so `bin/console --env=dev swoole:server:watch` starts the
  server in the `dev` environment.
- The server writes to the watcher's own standard output and error, not through the watcher. Its logs reach the
  terminal or `docker logs` as they would from `swoole:server:run`, however much it logs.

To watch other directories or poll more often, set `--path` and `--interval`. To pass options to
`swoole:server:run`, write them after `--`. The server gets them again on every restart:

```bash
bin/console swoole:server:watch --path=src --path=config --path=templates --interval=500 -- --host=0.0.0.0 --api
```

An option that you don't pass comes from `config/packages/swoole.yaml` on every restart. So a change to that file
takes effect on the next restart. See
[`swoole:server:watch`](console-commands.md#swooleserverwatch) for every option.

A restart costs a full boot of the kernel. For a faster reload of some changes, also turn on
[hot module reload](hot-module-reload.md). That page explains which changes a worker reload applies, and how HMR
works together with `swoole:server:watch`.

> [!TIP]
> To use a watcher of your own instead, set `swoole.http_server.hmr.enabled` to `external`, and run the server in
> debug mode. The bundle then lists the files that the server loaded before it created the workers in
> `nonReloadableFiles.txt` and `nonReloadableAppFiles.txt`. It writes them to the directory that
> `swoole.http_server.hmr.file_path` names. A change to a listed file or to the configuration needs a restart. A
> change to any other PHP file needs only `swoole:server:reload`.
