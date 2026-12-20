# Reload code changes with hot module reload

> [!WARNING]
> Hot module reload (HMR) is **alpha**. The modes, the configuration keys and the log messages on this page can
> change without a major release.

A worker keeps its memory between requests. That makes the server fast, and it also means that a file you edit
has no effect: the worker still runs the code it loaded when it started.

HMR solves part of this problem. A timer in each HTTP worker watches the files that the worker loaded. When one of
them changes, the server reloads its workers, and the next request runs the new code. Some changes are out of reach
of a reload. For those, HMR logs a warning, and [`swoole:server:watch`](#restart-the-server-for-the-other-changes)
restarts the server.

## Turn on HMR

HMR is on by default, in debug mode only. If `kernel.debug` is false, the bundle ignores
`swoole.http_server.hmr.enabled`.

```yaml
swoole:
    http_server:
        hmr:
            enabled: auto   # off, auto, inotify, stat or external
```

Choose the mode that fits your setup:

| Mode | What it does |
| --- | --- |
| `off` | Watches nothing. `false` means the same. |
| `auto` | Uses `inotify` if the `inotify` extension is loaded, and `stat` if not. This is the default. |
| `inotify` | The `inotify` extension reports changes to the watched files. |
| `stat` | PHP reads the modification time of each watched file. Use this mode where inotify does not work, for example on Docker bind mounts and on macOS. |
| `external` | Watches nothing. It writes the files loaded before the workers were created to `nonReloadableFiles.txt` and `nonReloadableAppFiles.txt`, for a script outside the server. `swoole.http_server.hmr.file_path` sets their directory, `%swoole_bundle.cache_dir%` by default. |

The timer runs every two seconds, in HTTP workers only. A reload still replaces the task workers too: a task
worker that runs [long-running commands](swoole-task-worker-commands.md) starts its commands again with the new
code. While one check is still running, the next one is skipped. A check waits on file I/O, so a slow check can take longer than the interval.

## Know which changes a reload applies

`Server::reload()` creates the workers again from the memory of the master process. So the question that decides
is not whether the file changed. The question is whether the master had already loaded the file when it created
the workers.

- **A class that no worker has loaded yet** is applied. Examples are a controller on a route that nobody has called
  yet, and a service that is created only when it is used. The new worker reads the class from disk. This is the
  case that HMR handles well.
- **A class that the master loaded while it booted the kernel** is not applied. Examples are the kernel, the
  bundles, the compiler passes, and every service class that the boot touched. The new worker inherits the class
  from the master, and PHP cannot declare a class twice. So the worker keeps the old code until it stops. For this
  reason, no watcher watches these files.
- **A file that the container was built from** is not applied. Examples are configuration files, routes and
  environment variables. PHP never includes these files, so no watcher watches them. The master also builds the
  container while it boots the kernel, before the server starts. A reloaded worker never boots a kernel, so it
  never builds a new container. If you delete the cache directory while the server runs, nothing changes, because
  no process reads it again.

If your application creates most of its services while it boots, HMR helps little. If your change is in
`config/`, HMR cannot help at all.

## Read the warning when a reload cannot help

Before each check, HMR asks whether a reload can apply what changed. If it cannot, HMR does not reload the workers,
because a reload would close every open connection and still leave the old code in place. It logs a warning on the
`swoole` channel instead:

```
[warning] Hot module reload is paused because the compiled container no longer matches the files it
was built from, and the kernel is booted before the workers fork, so no reloaded worker ever compiles
a new one. Reloading the workers cannot apply this, so the server has to be restarted - run it under
"swoole:server:watch" to have that done for you.
```

Each worker logs the warning once, not on every check. Nothing changes until you restart the server, and a
message every two seconds would hide the first one.

```mermaid
flowchart TD
    T["Timer, every 2 seconds"] --> C{"Container still fresh?"}
    C -- no --> W["Log the warning once"]
    C -- yes --> N{"Files loaded before the fork unchanged?"}
    N -- no --> W
    N -- yes --> F{"Watched file changed?"}
    F -- yes --> R["Reload the workers"]
    F -- no --> Z["Do nothing"]
```

Two checks decide, in this order. The first one that finds a problem writes the warning.

### The container check

`ContainerFreshness` checks whether the compiled container still matches the files that it was built from. Symfony
writes a `.meta` file next to the container, which lists every resource that the container was built from. The
check reads that file and asks each resource whether it is still fresh.

The check does not call `ConfigCache::isFresh()`. In debug mode, that method stores each answer in a static array,
keyed by values that do not change while the server runs. So its first answer would stay its answer for the life
of the process.

From inside a worker, this check finds changes to configuration files and globs. It does not find changes to
classes, because a `ReflectionClassResource` compares the class that the worker holds, and that class is the old
one. In the fixture application of the bundle, 164 of the 234 resources are of that type. The next check covers
them.

A container that was built with debug off has no `.meta` file. In that case, the check stays silent.

### The check of the files loaded before the fork

`NonReloadableCodeFreshness` checks whether any file that the workers cannot reload has changed since the server
started. The master records the list with `get_included_files()` before it creates the workers. Only the master
has the right list.

The check leaves out the `vendor` directory and the cache directory. In the fixture application, that removes
1317 of 1564 files, and keeps the check cheap.

The check compares content, not only the modification time. Git checkouts, editors and build steps often write a
file again with the same bytes. So the check compares the modification time and the size first. Only if one of
them changed does it compare an `xxh128` hash of the content. A warning always means a real change.

## Restart the server for the other changes

`swoole:server:watch` applies the changes that a reload cannot. It is not part of the server. It is a console
command that starts the server as a child process:

```mermaid
flowchart TD
    W["bin/console swoole:server:watch"] --> R["bin/console swoole:server:run, the master process"]
    R --> M["Manager process"]
    M --> W1["Worker 1"]
    M --> W2["Worker 2"]
```

The command polls `src` and `config` once a second. When a file changes, it runs `php -l` on every changed PHP
file, so a file with a syntax error does not stop the server. Then it stops the master with `SIGTERM`, kills any process of the
server that is left after `--stop-timeout`, and starts a new `swoole:server:run`. The new process boots a new kernel and creates new workers, so every change takes effect.

Before it starts the new process, the command deletes the cache directory of the kernel, but only if the container
is stale. It asks the same `ContainerFreshness` check as the HMR warning. Most restarts follow a change inside a
method, which does not affect the container, and a new container costs time on the next boot. The command does not
leave this decision to the kernel, for two reasons:

- A debug kernel rebuilds a stale container on boot, but not the service pools and warmed caches next to it.
- With debug off, the kernel does not check its container at all.

See [`swoole:server:watch`](console-commands.md#swooleserverwatch) for its options.

## Use HMR and `swoole:server:watch` together

In a development container, use both:

```yaml
swoole:
    http_server:
        hmr:
            enabled: auto
```

```dockerfile
CMD ["bin/console", "swoole:server:watch"]
```

HMR is the fast path for a change to a class that is loaded late: it reloads the workers and boots no kernel.
`swoole:server:watch` is the safe path for every change, at the cost of a full restart.

The two overlap. By default, `swoole:server:watch` watches `src` and `config`. A change under `src` first reloads
the workers, and about one second later `swoole:server:watch` restarts the whole server anyway. To keep HMR as the
fast path for your `src` files, start the watcher with `--path=config`.

## What HMR costs when the server stops

The HMR timer is a repeating timer on the event loop of the worker. A worker exits only when its event loop has no
events left. So a worker that still holds the timer waits for `max_wait_time` and is then stopped by force. With
the default of the extension, that costs three seconds per worker. Where `worker_max_wait_time` is higher, for
example for slow commands in task workers, it costs that value instead.

The bundle clears the timer in `onWorkerExit`, so the worker exits as soon as it is idle. Measured restarts with
HMR on are as fast as restarts without it.
