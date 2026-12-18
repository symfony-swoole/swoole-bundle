# Performance settings: the JIT and io_uring

Two settings outside the bundle change what a request costs on a Swoole server: OPcache's JIT, which pays off
and is off by default, and io_uring, which is on in some builds and needs care. The figures below come from one
benchmark: a Symfony app with Doctrine and MySQL on Swoole 6.2.6 and PHP 8.5, in reactor mode with 2 workers on
1 vCPU, at a fixed 2,500 requests a second. CPU is read from the container's cgroup. The JIT table ran
swoole-bundle 0.35.6; the io_uring table ran later builds patched to cut per-request overhead, so compare rows
within a table, not across them. Measure your own application before you rely on them.

The [demo project](https://github.com/symfony-swoole/swoole-bundle-symfony-demo) ships both: the JIT on in
[`docker/php.ini`](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/blob/master/docker/php.ini), and
io_uring as an opt-in build. Its wiki page
[Performance settings](https://github.com/symfony-swoole/swoole-bundle-symfony-demo/wiki/Performance-settings)
has the full tables.

## The JIT

PHP 8.4 and later ship with `opcache.jit=disable`. A server process lives long enough for the JIT to pay, so turn
it on, together with OPcache for the CLI:

```ini
opcache.enable_cli=1
opcache.jit=tracing
opcache.jit_buffer_size=64M
; with coroutines - see below
opcache.jit_max_exit_counters=65536
opcache.jit_max_root_traces=4096
```

CPU per request:

| JIT | Coroutines | No coroutines |
| --- | ---: | ---: |
| Off | 355 µs | 294 µs |
| Function | 354 µs | 275 µs |
| Tracing | 314 µs | 229 µs |
| Tracing, larger exit counters and root traces | 301 µs | 229 µs |

- **Use the tracing JIT.** It took 22% off a request without coroutines and 12% with them. The function JIT gave
  coroutines almost nothing.
- **With coroutines, raise `opcache.jit_max_exit_counters`.** The coroutine build compiles more code and fills the
  JIT's 8,192 exit counters; from then on the JIT stops compiling new hot code ("too many side exits") - 195
  functions against 7 without coroutines. 65,536 counters and 4,096 root traces brought that down to 9, for a
  further 2-4%. They cost nothing without coroutines.
- **Do not raise `opcache.jit_blacklist_root_trace` or `opcache.jit_blacklist_side_trace` instead.** At 255 the
  coroutine build never finished its first request: a worker spun in the JIT's trace-exit handling.
- **Keep the buffer at 128M or less on arm64.** Above that, PHP warns once at start and leaves the JIT off.

The setting alone does not prove the JIT runs: a disabled CLI OPcache, an oversized buffer or Xdebug leave it off
with no more than a warning at start. Ask a worker:

```php
opcache_get_status(false)['jit']['on']; // true when it runs
```

## io_uring

Both extensions can be built with io_uring, Linux's interface for asynchronous I/O: OpenSwoole with
`--enable-io-uring`, Swoole with `--enable-iouring` (and `--enable-uring-socket` for sockets). Neither is by
default, but builds that enable it - swoole-bundle's own CI images among them - need care.

| io_uring | CPU, coroutines | CPU, no coroutines | Median, coroutines | Median, no coroutines |
| --- | ---: | ---: | ---: | ---: |
| On (Swoole 6.2.6) | 258.6 µs | 220.5 µs | 0.94 ms | 0.92 ms |
| Off | 264.5 µs | 213.6 µs | 0.85 ms | 0.86 ms |

In that benchmark it saved no CPU overall: 2% less with coroutines, 3% more without, and slower median responses
in both. Build without it unless your own measurements say otherwise.

If you do use it:

- **Docker's default seccomp profile blocks io_uring.** Swoole then stops with a fatal error in every worker that
  creates a ring ("Failed to initialize io_uring instance; ... Operation not permitted"), and the server stops
  answering. OpenSwoole falls back to its thread pool, without a word at the default log level. Run the container with `--security-opt seccomp=unconfined`, or with a seccomp
  profile that adds `io_uring_setup`, `io_uring_enter` and `io_uring_register` to Docker's default. Check what
  your orchestrator's default profile allows.
- **Raise the locked-memory limit.** Each ring pins memory against it, and Swoole treats a ring it cannot create
  as fatal. The bundle's test containers run with `--ulimit memlock=-1`, because several servers at once outgrow
  Docker's 8 MB default.
- **Swoole checks the running kernel.** Built against a liburing that has io_uring's futex and ftruncate
  operations, Swoole needs a kernel that has them too - futex from Linux 6.7, ftruncate from 6.9 - and otherwise
  stops with "The running kernel does not support ...". A container runs on its host's kernel, whatever its image
  was built on.
