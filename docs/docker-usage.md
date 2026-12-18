# Docker usage

## Streaming logs

Symfony application logs are kept in files by default. In Docker containers, which should be ephemeral, you should either stream logs to specific service (like AWS CloudWatch) or print them to the `stdout` or `sterr` streams. For both cases you should use `monolog` bundle.

```bash
composer require monolog
```

### Streaming Symfony application logs to the container's output

The [demo project](https://github.com/symfony-swoole/swoole-bundle-symfony-demo) sends every log to the
container's output. Relevant configuration files:

- [config/packages/monolog.yaml](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/blob/master/config/packages/monolog.yaml) - application logs to `stderr`, access logs to `stdout`
- [config/packages/swoole.yaml](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/blob/master/config/packages/swoole.yaml) - Swoole's own log, see below

### Streaming Swoole HTTP Server logs to the container's output

Swoole writes its internal log to `swoole.http_server.settings.log_file`, which defaults to a file in
`%kernel.logs_dir%`. Point it at the container's output instead:

```yaml
# source: https://github.com/symfony-swoole/swoole-bundle-symfony-demo/blob/master/config/packages/swoole.yaml

swoole:
    http_server:
        settings:
            log_file: /proc/self/fd/2
```

### Debug log configuration

To enable debug log processor when Symfony is run from CLI set env variable `APP_RUNTIME_MODE: 'web=1'`, or parameter `kernel.runtime_mode.web: true` (Since Symfony ^6.4). 
Without debug log processor, there are no logs being shown in the symfony profiler.

## Recommended Dockerfile

The demo project's [Dockerfile](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/blob/master/Dockerfile) builds a production image for every PHP version and extension
the bundle supports, and its CI checks each of them. Its
[wiki page](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/wiki/Building-your-own-image) explains
every stage. In short:

- Compile the extensions in a stage of their own and copy only `/usr/local/lib/php/extensions/` and
  `/usr/local/etc/php/conf.d/` into the final image, so no compiler ships with it.
- Build OpenSwoole or Swoole from its git tag (`phpize && ./configure && make`); Swoole 6 needs `openssl-dev` to
  configure. Install other extensions with [PIE](https://github.com/php/pie): the `php:8.6` images no longer ship
  `pecl`.
- Enable OPcache for the CLI (`opcache.enable_cli=1`): the server is a CLI process. Turn on the tracing JIT, which
  PHP 8.4 and later ship off, and build without io_uring unless you have measured that it helps: see
  [Performance settings](performance-settings.md).
- Install the dependencies before copying the source, dump an authoritative classmap, run
  `composer dump-env prod`, and warm the cache at build time. Resolve `composer.lock` with the extension the image
  builds: the bundle requires `upscale/ext-openswoole` or `upscale/ext-swoole`, whichever matches the extension
  present, so a lock resolved with OpenSwoole does not install where only Swoole is.
- Run as an unprivileged user, with `bin/console swoole:server:run` as the container's command, so the
  orchestrator supervises the server itself.

```dockerfile
ARG PHP_TAG="8.4-cli-alpine3.23"

FROM php:${PHP_TAG} AS extensions
RUN apk add --no-cache $PHPIZE_DEPS linux-headers git openssl-dev
# for Swoole: swoole/swoole-src, v6.3.1, swoole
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
        opcache.jit_max_exit_counters=65536 opcache.jit_max_root_traces=4096 \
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

## Demo project

[`symfony-swoole/swoole-bundle-symfony-demo`](https://github.com/symfony-swoole/swoole-bundle-symfony-demo) runs a
Symfony application on the bundle in Docker - on any supported PHP version, with OpenSwoole or Swoole, with or
without coroutines:

```bash
git clone https://github.com/symfony-swoole/swoole-bundle-symfony-demo.git
cd swoole-bundle-symfony-demo
docker compose up
```

## Local development

For easy local realtime app development use entry point file bellow. For non test/development env script will run server with standard command `bin/console swoole:server:run`.
After swoole server start, script will watch for file changes and perform soft or hard swoole server reload.

### Recommended: `swoole:server:watch`

The `swoole:server:watch` console command is the recommended local dev entrypoint: it supervises `bin/console swoole:server:run` as a managed child process and performs a full server restart whenever any watched file changes — `.php` files added, deleted or edited, and config files (`.yaml`, `.yml`, `.xml`, `.env`, `.neon`, `.ini`, or anything under a `config/` directory). Before restarting, it runs `php -l` on the changed/added `.php` files and skips the restart if a syntax error is found, keeping the previously running (working) server up; it then stays quiet until you save again. No `inotify` extension is required — it polls file modification times, so this works in Docker and on macOS.

A full restart is used for every change on purpose. A worker reload (`hmr.enabled: auto|stat|inotify`) can only apply edits to files that were **not** already loaded before the workers forked — `StatHMR::boot()`/`InotifyHMR::boot()` mark everything in `get_included_files()` non-reloadable, because PHP cannot redeclare a class a forked worker already has in memory.

```bash
bin/console swoole:server:watch
```

Options:

- `--path` (repeatable, default `src config`): directories to watch, relative to the project directory.
- `--interval` (milliseconds, default `1000`): poll interval.

```bash
bin/console swoole:server:watch --path=src --path=config --path=templates --interval=500
```

Anything after `--` is forwarded verbatim to the supervised `swoole:server:run` and re-applied on every restart, so every option that command accepts (`--host`, `--port`, `--serve-static`, `--public-dir`, `--trusted-hosts`, `--trusted-proxies`, `--api`, `--api-port`) works here too:

```bash
bin/console swoole:server:watch --interval=500 -- --host=0.0.0.0 --port=9501 --api
```

Options you do not pass are left alone, so the server keeps resolving them from `config/packages/swoole.yaml` on every restart — editing that config, which is exactly what triggers a restart, takes effect instead of being overridden by values frozen when the watcher started.

The supervised server inherits the watcher's full environment, and `APP_ENV` / `APP_DEBUG` are forwarded explicitly, so `bin/console --env=dev swoole:server:watch` starts the child in the same kernel environment even when it was selected via a console flag rather than an environment variable.

### External `inotifywait` script (legacy)

Requirements:

> **Tip:** For a simpler setup that needs no `inotify-tools` and works on macOS, set `hmr: enabled: stat` (or leave the default `auto`, which falls back to `stat` when the `inotify` extension is absent). It polls file modification times from PHP and triggers a graceful worker reload in-process — no external watcher script required. The `external` recipe below remains available if you prefer an external watcher.

- In swoole configuration set `hmr: enabled: ` to `external`.
- You can configure `file_path`, don forget to reflect this path in shell script bellow.
- For `inotifywait` command you need to install lib `inotify-tools` (standard lib available in official repositories).
- In some cases, big/more projects inotify watch limit can be reached, then you need just increase `max_user_watches`.

Configuration:

- Edit: `appDir`, `cacheDir` base on your app configuration
- `inotifywait` line with folders to watch for changes can be adjusted too

```shell
#!/bin/bash

# not compatible with: set -e
set -o pipefail

if [[ $ENV != "test" && $ENV != "development" ]]; then

    # production, staging, feature, ...
    exec bin/console swoole:server:run;

else

  envCache='test';
  if [[ $ENV == "development" ]]; then
    envCache='dev';
  fi

  # edit paths to your app needs
  appDir="/var/www";
  appCacheDir="${appDir}/var/cache";
  cacheDir="${appCacheDir}/${envCache}/swoole_bundle";
  # pid file must be outside env cache to prevent deletion (cache:clear, ...)
  pidFile="${appCacheDir}/swoole_${ENV}.pid";

  if [ -z "$(which inotifywait)" ]; then
      echo "inotifywait not installed. Running swoole without reload.";
      echo "In most distros, it is available in the inotify-tools package.";
      exec bin/console swoole:server:run;
  fi

  # start server in detached mode
  # --pid-file is used to distinct pid file for local test/dev environment
  bin/console swoole:server:start --open-console --pid-file="$pidFile";

  # files included before server start cannot be reloaded - server hard restart
  IFS=$'\n' read -d '' -r -a nonReloadableFiles < ${cacheDir}/nonReloadableFiles.txt;
  IFS=$'\n' read -d '' -r -a nonReloadableAppFiles < ${cacheDir}/nonReloadableAppFiles.txt;
  #echo "${nonReloadableFiles[@]}"

  # https://linux.die.net/man/1/inotifywait
  # -r recursively
  # -q quiet
  # -e events
  # -m monitor, execute indefinitely

  lastModificationTime=0;

  # %w%f - full path with file name
  # %T - timestamp
  inotifywait -rmq -e modify -e delete ${appDir}/config ${appDir}/src ${appDir}/vendor/composer ${appDir}/tests --format %w%f:%T --timefmt %s | while IFS=':' read -r changedFile changedTime; do

    # skip if file contains ~ on end (can be changed below in array comparison somehow)
    if [[ $changedFile == *~ ]]; then
        continue ;
    fi

    # if modification time is different, there are more events/files in same sec, we want only first
    if [[ "$changedTime" =~ ^[0-9]+$ && ${lastModificationTime} -lt "$changedTime" ]]; then

      lastModificationTime=$changedTime;

      if [[ "${nonReloadableFiles[*]}" =~ $changedFile ]]; then

        echo "Changed file:timestamp:  $changedFile:$changedTime";

        # check if application files are valid by php lint
        if time printf "%s\0" "${nonReloadableAppFiles[@]}" | xargs -0 -n 1 -P $(nproc) php -l &> /dev/null; then
          if ! time bin/console swoole:server:stop --no-delay --pid-file="$pidFile"; then
              # in some cases (invalid app settings) stop command is failing
              continue ;
          fi

          # wait until port is available again, close connection coroutine has 3 sec timeout (can be configured)
          while timeout 1 bash -c "(echo > /dev/tcp/0.0.0.0/80) &>/dev/null"; do sleep 0.05; done

          bin/console swoole:server:start --open-console --pid-file="$pidFile";
          # refresh arrays of files
          IFS=$'\n' read -d '' -r -a nonReloadableFiles < ${cacheDir}/nonReloadableFiles.txt;
          IFS=$'\n' read -d '' -r -a nonReloadableAppFiles < ${cacheDir}/nonReloadableAppFiles.txt;

        else
          echo "Status code: ${PIPESTATUS[0]}, skip hard reload server, php files are not valid";
        fi

      else

        bin/console swoole:server:reload --pid-file="$pidFile";

      fi
    fi
  done

fi

```

