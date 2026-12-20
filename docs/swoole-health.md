# Add a liveness endpoint

The server answers requests from a fixed pool of workers. When every worker is busy, new connections wait in a
queue. A liveness probe that calls your application or the API server waits in the same queue. If the probe times
out, the orchestrator restarts a container that was only busy, and takes capacity away from a service that already
had too little.

The liveness endpoint does not use the pool. A process of its own serves it, which the bundle adds with
`Swoole\Server::addProcess()`. A second listener on the server would not help, because the server would dispatch
its requests to the same busy workers.

## Turn on the endpoint

1. Turn on `swoole.http_server.healthcheck`:

    ```yaml
    swoole:
        http_server:
            healthcheck: true
    ```

    `true` is short for these defaults:

    ```yaml
    swoole:
        http_server:
            healthcheck:
                enabled: true
                host: 0.0.0.0
                port: 9300
                path: /healthz
    ```

    The path must start with `/`.

2. Start the server and call the endpoint:

    ```console
    $ curl -i http://localhost:9300/healthz
    HTTP/1.1 200 OK
    Content-Type: application/json

    {"ok":true}
    ```

3. Point the liveness probe of your orchestrator at the port and the path, for example in Kubernetes:

    ```yaml
    livenessProbe:
        httpGet:
            path: /healthz
            port: 9300
    ```

The endpoint answers any other path with `404` and `{"ok":false}`. It ignores the query string.

The manager process supervises the endpoint process as it supervises a worker: if the process stops, the manager
starts it again. If the process cannot bind its port, it waits five seconds and stops with an error, and the manager
starts it again.

Without checks, the answer is static. It reports that the server has a process that can accept a connection and
reply, which is what a liveness probe asks. Don't check a database from a liveness probe. A short outage of the
database then restarts every replica at once, which usually does more harm than the outage.

## Add your own checks

If you want the endpoint to report more, implement `HealthCheck`:

```php
use SwooleBundle\SwooleBundle\Server\Health\HealthCheck;
use SwooleBundle\SwooleBundle\Server\Health\HealthCheckResult;

final readonly class DiskSpaceCheck implements HealthCheck
{
    public function name(): string
    {
        return 'disk_space';
    }

    public function check(): HealthCheckResult
    {
        $free = disk_free_space('/');

        if ($free === false || $free < 100 * 1024 * 1024) {
            return HealthCheckResult::unhealthy('less than 100MB free');
        }

        return HealthCheckResult::healthy();
    }
}
```

The bundle autoconfigures every `HealthCheck`, so a registered service is enough. If you turned off
autoconfiguration for the service, tag it `swoole_bundle.health_check`.

Follow these rules for a check:

- **Give each check a unique name.** The endpoint reports each result under its name, and two checks with the same
  name overwrite each other. The bundle stores the results in a `Swoole\Table`, so keep the name to 63 bytes or
  less.
- **Keep the detail short.** The bundle keeps at most 255 characters of it.
- **Throw if you like.** A check that throws counts as unhealthy, with the message of the exception as its detail.

The endpoint reports every check next to the static answer. If one check fails, the endpoint fails:

```console
$ curl -i http://localhost:9300/healthz
HTTP/1.1 503 Service Unavailable
Content-Type: application/json

{"ok":false,"checks":{"disk_space":{"ok":false,"detail":"less than 100MB free"}}}
```

### Set how often the checks run

The endpoint does not run the checks while it serves a probe. A second process, the health evaluator, runs every
check on an interval and records each result in shared memory. The endpoint answers from that record and never
waits for a check.

```yaml
swoole:
    http_server:
        healthcheck:
            enabled: true
            checks:
                # seconds between two runs of every registered check
                interval: 5
                # seconds after which a result no longer counts as current
                staleness_threshold: 15
```

A check that hangs cannot delay a probe. It can only stop the results from being updated. If the last complete run
of the checks is older than `staleness_threshold`, the endpoint reports unhealthy:

```console
$ curl -i http://localhost:9300/healthz
HTTP/1.1 503 Service Unavailable

{"ok":false,"stale":true,"checks":{"disk_space":{"ok":true,"detail":""}}}
```

A run counts as complete only after every check has run. So a run that stops halfway reads as stale, not as
partly fresh.

> [!IMPORTANT]
> The results are also stale from the start of the server until the end of the first run. Give your startup probe
> enough time for that run.

The evaluator process exists only when at least one check is registered. Without checks, the endpoint costs one
process and answers as in [Turn on the endpoint](#turn-on-the-endpoint).

### Open resources inside `check()`

The bundle forks the evaluator process from the master process, so the evaluator inherits the open file
descriptors of the master. A connection that is open before the fork is shared with the master and every worker.
If two processes read from the same socket, each one corrupts the traffic of the other.

The evaluator gets the checks from the container inside the forked process, on its first run. So a check that it
constructs there opens nothing in the master. Keep it that way: open what a check needs inside `check()`, not in a
constructor that could run earlier.

The fork also means that a check cannot read state that a worker holds in memory. The check would read its own
copy. To report on work that runs in a worker, have the worker write to shared memory, and have the check read
from there. See
[reporting on the loops themselves](swoole-task-worker-commands.md#reporting-on-the-loops-themselves).

## How the endpoint stays responsive

The endpoint and the evaluator are two processes next to the workers:

```mermaid
flowchart TD
    Master["Master process"] --> Manager["Manager process"]
    Manager --> Workers["Workers"]
    Manager --> Endpoint["Endpoint process: accepts probes, reads the results"]
    Manager --> Evaluator["Evaluator process: runs the checks, writes the results"]
    Evaluator -- "shared memory" --> Endpoint
```

A slow client could also hold up the endpoint, because a single process serves it. If that process served one
connection at a time, a connection that stalls halfway through a request would delay every probe behind it. The
endpoint guards against that in three ways:

- **It serves all open connections together.** A client that stops sending waits on its own, and a probe that
  arrives after it gets its answer at once.
- **It gives each connection two seconds,** counted from when it accepted the connection. Bytes that arrive later
  do not extend that time. So a client that sends a request one header at a time is dropped.
- **It accepts at most 16 KiB of request headers.** It drops a connection that sends more, and does not buffer it.

The endpoint closes a dropped connection without an answer. A probe that sends a complete request is never
dropped, so a working client never notices these limits.

## Serve probes for a worker-only deployment

The endpoint is a process of its own, not a route. So it also serves a liveness probe for a server that serves no
application traffic, for example a server whose only job is to run worker loops in task workers. That setup is
described in [the worker unit](swoole-task-worker-commands.md#the-worker-unit), which is **experimental**.
