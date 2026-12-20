# Tune OPcache, the JIT and io_uring

Three settings outside the bundle change what a request costs on the server:

- OPcache, which does nothing for the server until you turn it on for the CLI
- the JIT, which pays off on a server and is off by default
- io_uring, which some builds of the extension turn on, and which needs care in a container

The [demo project](demo.md) uses all three: OPcache and the tracing JIT in
[`docker/php.ini`](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/blob/master/docker/php.ini), and
io_uring as an opt-in build.

## Benchmark conditions

The figures on this page come from one benchmark:

- a Symfony application with Doctrine and MySQL
- Swoole 6.2.6 and PHP 8.5
- `swoole.http_server.running_mode: reactor`, with 2 workers on 1 vCPU
- a fixed load of 2,500 requests a second

CPU is read from the cgroup of the container. The JIT table ran the bundle at version 0.35.6. The io_uring table
ran later builds that were patched to cut the overhead of each request. Compare rows within one table, not across
the two tables. Measure your own application before you rely on these figures.

## Turn on OPcache and the JIT

Add these settings to the `php.ini` of the server, or to a file in its `conf.d` directory:

```ini
opcache.enable_cli=1
opcache.jit=tracing
opcache.jit_buffer_size=64M
```

Each setting does one job:

- **`opcache.enable_cli=1`.** The server is a CLI process: `swoole:server:run` starts it from `bin/console`.
  Without this setting, OPcache caches no file of the server, and the JIT doesn't run.
- **`opcache.jit=tracing`.** PHP 8.4 and later ship with `opcache.jit=disable`. A worker lives long enough for the
  JIT to pay off. Use the tracing JIT, not the function JIT.
- **`opcache.jit_buffer_size=64M`.** The memory that the JIT compiles code into.

> [!WARNING]
> On arm64, keep `opcache.jit_buffer_size` at 128M or less. Above 128M, PHP writes one warning at start and leaves
> the JIT off.

These settings work with coroutines too. With coroutines, also raise two limits of the JIT, as
[Raise the JIT's limits with coroutines](#raise-the-jits-limits-with-coroutines) explains.

> [!IMPORTANT]
> Use PHP 8.4.18 or later, or PHP 8.5.3 or later. Earlier releases have a bug in the garbage collector
> ([php/php-src#20766](https://github.com/php/php-src/pull/20766)) that the tracing JIT brings out: the collector can
> use the memory of a `foreach` variable after the engine has freed it. On PHP 8.4.15, 8.4.16 and 8.4.17, every run
> of `cache:clear` in the bundle's coroutines test environment crashed or hung. On PHP 8.4.28, all of the bundle's
> coroutine feature tests passed. The official `php:8.4-cli-alpine3.21` and `php:8.5-cli-alpine3.21` images stopped
> at PHP 8.4.15 and 8.5.0 in November 2025. Use a tag of a current Alpine release.

### What the JIT saves

The tracing JIT took 22% off the CPU of a request without coroutines, and 12% with them. The function JIT gave
coroutines almost nothing.

| JIT | CPU a request, coroutines | CPU a request, no coroutines |
| --- | ---: | ---: |
| Off | 355 µs | 294 µs |
| Function | 354 µs | 275 µs |
| Tracing | 314 µs | 229 µs |
| Tracing, larger exit counters and root traces | 301 µs | 229 µs |

### Raise the JIT's limits with coroutines

The coroutine build compiles more code than a build without coroutines. It fills the 8,192 exit counters that the
JIT has by default. From then on, the JIT stops compiling new hot code, and its debug output says "too many side
exits". In the benchmark, the JIT gave up on 195 functions with coroutines, against 7 without them. With the two
limits raised, it gave up on 9, and saved a further 2 to 4% of CPU. The last row of the table shows that gain.

Add the two limits to the settings of the server:

```ini
opcache.jit_max_exit_counters=65536
opcache.jit_max_root_traces=4096
```

With these limits, all 46 of the bundle's coroutine feature tests passed on PHP 8.4.28 with OpenSwoole 26.11.1, in
December 2026.

> [!WARNING]
> On arm64, the tracing JIT of PHP 8.4, 8.5 and 8.6 can link a guard to the wrong side trace once its code spans
> more than 1 MB ([php/php-src#26393](https://github.com/php/php-src/issues/26393)). The process then usually
> crashes with signal 11. No release fixes it yet, in December 2026. The raised limits make it more likely, because
> the JIT compiles more code. The demo hit it on PHP 8.6.1, in the `cache:warmup` of its coroutines environment. On
> x86-64, the JIT is not affected.

On arm64, run the commands that dump the container with the JIT off, for example
`php -d opcache.jit=disable bin/console cache:warmup` in the build of your image. A one-off command gains nothing
from the JIT. If a worker crashes with signal 11 on arm64, try the default limits.

> [!CAUTION]
> Don't raise `opcache.jit_blacklist_root_trace` or `opcache.jit_blacklist_side_trace` either. At 255, the coroutine
> build never finished its first request: a worker spun in the trace-exit handling of the JIT.

### Check that the JIT runs

The settings alone don't prove that the JIT runs. Each of these leaves the JIT off, with no more than one warning
at start:

- `opcache.enable_cli` left at 0
- a JIT buffer above 128M on arm64
- Xdebug

To check, run this code in a worker, for example in a controller:

```php
$jit = opcache_get_status(false)['jit'];

$jit['on'];                                // true when the JIT runs
$jit['buffer_size'] - $jit['buffer_free']; // grows as the JIT compiles code
```

Make sure that `on` is `true`. Then send the server some traffic and run the code again. The used part of the
buffer must grow. If `on` is `true` and the used part stays the same, the JIT compiles nothing.

## Use the OPcache blacklist file if the container crashes a worker

With coroutines on, the bundle writes an OPcache blacklist file. You don't need to set it up. Use it only if a
process crashes with a segmentation fault while it loads the container, and none of the PHP bugs on this page
explains the crash.

### What the blacklist file holds

With coroutines on, the bundle overrides the container class that Symfony compiles. It renames the original class
and its file, and generates a new container class that extends the original one. It also writes an OPcache
blacklist file to `swoole_bundle/opcache/blacklist.txt` in the cache directory of the kernel. The file names the two
container files: the original one and the overridden one. Without coroutines, the bundle doesn't override the
container and doesn't write the file.

Nothing in the bundle reads the file, and nothing turns the setting on for you. The bundle added the file in
January 2023, after workers crashed with a segmentation fault as they loaded the two container classes with
`opcache.enable_cli=1`.

Those crashes didn't come back in December 2026. With `opcache.enable_cli=1`, with or without the tracing JIT, the
bundle's coroutine feature tests passed without the blacklist file. The blacklist file doesn't prevent the crashes
of the garbage collector bug above: on PHP 8.4.15, the same 10 tests crashed with the file set.

### Set the blacklist

1. Add the setting to the `php.ini` of the server:

    ```ini
    opcache.blacklist_filename=/app/var/cache/prod/swoole_bundle/opcache/blacklist.txt
    ```

    Replace `/app` with the directory of your project, and `prod` with your environment. The setting also accepts a
    glob, which covers every environment:

    ```ini
    opcache.blacklist_filename=/app/var/cache/*/swoole_bundle/opcache/blacklist.txt
    ```

2. Build the container before PHP starts the server, for example with `bin/console cache:warmup` in the build of
   your image. PHP reads the blacklist once, at startup, and the file exists only after the container is built.

OPcache then leaves the two container files out of its cache, and still caches every other file.

## Decide whether to build with io_uring

Both extensions can be built with io_uring, the Linux interface for asynchronous I/O:

- OpenSwoole with `--enable-io-uring`
- Swoole with `--enable-iouring`, and also `--enable-uring-socket` for sockets

Neither extension enables io_uring by default. Some builds do, among them the CI images of the bundle.

| io_uring | CPU, coroutines | CPU, no coroutines | Median, coroutines | Median, no coroutines |
| --- | ---: | ---: | ---: | ---: |
| On (Swoole 6.2.6) | 258.6 µs | 220.5 µs | 0.94 ms | 0.92 ms |
| Off | 264.5 µs | 213.6 µs | 0.85 ms | 0.86 ms |

In that benchmark, io_uring saved no CPU overall. It used 2% less CPU with coroutines and 3% more without them.
The median response was slower in both cases. Build without io_uring unless your own measurements show that it
helps.

When an OpenSwoole build defines the `OPENSWOOLE_IO_URING` constant, the bundle also accepts `iouring` as a value
of `swoole.http_server.running_mode`. The benchmark did not measure that running mode.

### Run an io_uring build in a container

If you build with io_uring, prepare the container for it:

1. **Allow the io_uring system calls.** Docker's default seccomp profile blocks io_uring. Swoole then stops with a
   fatal error in every worker that creates a ring ("Failed to initialize io_uring instance; ... Operation not
   permitted"), and the server stops answering. OpenSwoole falls back to its thread pool, and logs nothing about
   it at the default log level. Run the container with `--security-opt seccomp=unconfined`, or with a seccomp
   profile that adds `io_uring_setup`, `io_uring_enter` and `io_uring_register` to Docker's default profile. Check
   what the default profile of your orchestrator allows.
2. **Raise the locked-memory limit.** Each ring pins memory against that limit, and Swoole treats a ring that it
   cannot create as a fatal error. The test containers of the bundle run with `--ulimit memlock=-1`, because
   several servers at once outgrow Docker's default of 8 MB.
3. **Check the kernel of the host.** Swoole checks the kernel it runs on. If Swoole was built against a liburing
   that has the futex and ftruncate operations of io_uring, it needs a kernel that has them too: futex from
   Linux 6.7, ftruncate from Linux 6.9. On an older kernel, Swoole stops with "The running kernel does not support
   ...". A container runs on the kernel of its host, whatever image it was built from.
