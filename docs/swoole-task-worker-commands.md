# Long-running commands in task workers

> [!WARNING]
> This feature is **experimental**, with coroutines on and with coroutines off. The configuration keys,
> the service names and the shutdown behaviour can change without a major release. Neither mode has run
> in production yet. Try it in a staging environment first.

The bundle can run console commands such as `messenger:consume` inside the server's task workers. The
server's manager process then supervises the commands together with the HTTP workers. It starts the
commands with the server, restarts them when they end, and stops them with the server. One image runs
both your HTTP application and your consumers, and you need no supervisor such as supervisord.

List the commands under `swoole.task_worker.commands`:

```yaml
swoole:
    task_worker:
        commands:
            - 'messenger:consume default scheduling --memory-limit=512M'
```

Any console command works, not only `messenger:consume`:

```yaml
swoole:
    task_worker:
        commands:
            - 'app:projection:run --memory-limit=512M'
```

## The worker unit

The feature exists for one deployment shape: a single unit that answers HTTP health checks while it
runs several worker loops at once.

A deployment with a supervisor can't give you both. A `messenger:consume` container is one process that
runs one loop, and it has no HTTP endpoint for a liveness probe. An orchestrator can only ask whether the
process exists. A consumer stuck on a dead broker connection answers that question as well as a healthy
one. Several consumers need several containers, or a supervisor inside one container, and neither gives
a probe anything to call. An HTTP server added to a consumer, or a sidecar, adds the probe back, but
also adds one more part to run.

A server with task worker commands is one process tree that has both:

```yaml
swoole:
    http_server:
        healthcheck:
            enabled: true
            port: 9300
        settings:
            worker_count: 1        # serves no traffic, it keeps the server up
    platform:
        coroutines:
            enabled: true
    task_worker:
        settings:
            worker_count: 1
        commands:
            -
                - 'messenger:consume default --memory-limit=170M'
                - 'messenger:consume scheduling --memory-limit=170M'
                - 'app:projection:run --memory-limit=170M'
```

This runs three loops in one task worker, and `/healthz` on port 9300 answers the whole time. A process
of its own serves the [liveness endpoint](swoole-health.md), not the worker pool. The endpoint answers
while every loop is busy, so a busy unit doesn't look like a dead one.

Compared with one container for each consumer, the worker unit gives you these benefits:

- One image and one deployable for the API and the consumers.
- A real liveness probe on a unit that runs only workers. The orchestrator restarts the unit on the same
  signal that it uses for everything else.
- Several loops in one process, so a quiet consumer doesn't cost a container.
- Restarts after `--memory-limit` by Swoole's manager process, without supervisord. See
  [Memory limits and restarts](#memory-limits-and-restarts).
- Health checks of your own. A class that implements `HealthCheck` can report on the work of the
  unit, not only on whether the unit is alive.

### What you give up

A container for each consumer isolates the consumers from each other. The worker unit gives up part of
that isolation:

- **The unit fails as a whole.** One probe covers the whole unit. A check that fails because one loop is
  stuck restarts every loop in the unit.
- **Every replica runs every command.** Three pods run three copies of each loop. That is right for a
  messenger consumer, and wrong for a job that must run only once.
- **You scale the unit, not the consumer.** To give a busy queue four replicas and a quiet queue one,
  split the consumers into two units.

### Reporting on the loops themselves

A `HealthCheck` runs in the health evaluator process, which is forked from the master process. It doesn't
run in the task worker, so it can't read a property that the consumer sets. A check that reads one reads
its own copy of that memory.

To report on a loop, make the loop write to shared memory and make the check read it. A `Swoole\Atomic`
that holds the time of the last progress is usually enough:

```php
use Swoole\Atomic;
use SwooleBundle\SwooleBundle\Server\Health\HealthCheck;
use SwooleBundle\SwooleBundle\Server\Health\HealthCheckResult;

final readonly class ConsumerProgressCheck implements HealthCheck
{
    public function __construct(private Atomic $lastMessageAt) {}

    public function name(): string
    {
        return 'consumer_progress';
    }

    public function check(): HealthCheckResult
    {
        $last = $this->lastMessageAt->get();

        if ($last > 0 && time() - $last > 300) {
            return HealthCheckResult::unhealthy('no message handled in 5 minutes');
        }

        return HealthCheckResult::healthy();
    }
}
```

The master process must create the `Swoole\Atomic` before it forks the workers. Shared memory created
after the fork is private to the process that created it. One way is to pass the service to a class that
implements `SwooleBundle\SwooleBundle\Server\Configurator\Configurator`, because the master builds
every configurator before the fork. The bundle does the same for its own stop flag, in
[`WithWorkerStopSignal`](../src/Bridge/Symfony/TaskWorker/WithWorkerStopSignal.php).

> [!CAUTION]
> Decide what "no progress" means for each queue before you connect the check to a probe. On a queue that
> is empty every night, the check above restarts a healthy unit every five minutes.

## Configure the commands

Each entry in `swoole.task_worker.commands` is a group. A group claims one task worker of its own. An
entry that is a string is a group of one command. An entry that is a list runs its commands side by side
in one task worker, each in its own coroutine.

### Run one command in each task worker

List each command as a string. This works with coroutines on and with coroutines off:

```yaml
swoole:
    task_worker:
        commands:
            - 'messenger:consume default --memory-limit=512M'       # task worker 0
            - 'messenger:consume scheduling --memory-limit=512M'    # task worker 1
```

### Run several commands in one task worker

1. Turn on coroutines with `swoole.platform.coroutines.enabled`. Without coroutines, the bundle refuses
   a group of more than one command when it compiles the container. A command without coroutines blocks
   its task worker, so a second command in the group could never start.
2. List the commands of the group as a nested list:

    ```yaml
    swoole:
        platform:
            coroutines:
                enabled: true
        task_worker:
            settings:
                worker_count: 4        # optional, defaults to the number of groups
            commands:
                - 'messenger:consume default --memory-limit=512M'       # task worker 0
                -                                                        # task worker 1
                    - 'messenger:consume scheduling --memory-limit=170M'
                    - 'messenger:consume scheduling --memory-limit=170M'
                    - 'app:projection:run --memory-limit=170M'
    ```

3. Divide the memory budget of the task worker across the commands of the group. The memory limit of each
   command applies to the whole process. See [Memory limits and restarts](#memory-limits-and-restarts).

The value of `swoole.task_worker.settings.worker_count` decides how many task workers start:

| `worker_count` | Result |
| --- | --- |
| not set | One task worker for each group. |
| lower than the number of groups | Configuration error. Every group needs a task worker of its own. |
| higher than the number of groups | The extra task workers run no commands. They stay ordinary task workers, for example for the [task transport](swoole-task-symfony-messenger-transport.md). |
| `auto` or an env placeholder | The number of CPU cores, or the value of the variable. The server checks it against the number of groups when it starts, and does not start if it is lower. |

### Run several consumers of one queue

A group can list the same consumer more than once. That is how one unit puts several consumers on a busy
queue:

```yaml
framework:
    messenger:
        transports:
            default: 'doctrine://default?queue_name=default'

swoole:
    platform:
        coroutines:
            enabled: true
    task_worker:
        commands:
            -
                - 'messenger:consume default --memory-limit=128M'
                - 'messenger:consume default --memory-limit=128M'
                - 'messenger:consume default --memory-limit=128M'
                - 'messenger:consume default --memory-limit=128M'
```

You need nothing else for the queue. The Doctrine transport reads with `SELECT ... FOR UPDATE SKIP
LOCKED`, so each row goes to exactly one consumer.

The transport service needs more care, and the bundle takes it for you. A transport keeps state about
its own progress through the queue. For example, `DoctrineTransport` keeps one `DoctrineReceiver`, and
`DoctrineReceiver::$retryingSafetyCounter` counts consecutive deadlocks. If four consumers share one
transport, a poll by one consumer resets the count of another. Three deadlocks spread over three
consumers then trip a limit meant for three in a row on one consumer.

The bundle gives each coroutine a transport of its own. It doesn't pool the transport service itself,
because Symfony defines that service only as `TransportInterface`. A proxy generated from that interface
would hide the other interfaces of the real transport, such as `SetupableTransportInterface`, and
`messenger:setup-transports` would skip the transport without a word. The bundle wraps each service
tagged `messenger.transport_factory` instead. The wrapped `createTransport()` returns a proxy, and the
proxy calls the real factory once for each coroutine. Decorators of `messenger.transport_factory` keep
working, because what they hold is the proxy.

#### When a transport stays shared

The bundle reads what a factory builds from its class name: `XTransportFactory` builds `XTransport` in
the same namespace. If that doesn't work, it leaves the factory and its transports shared, and the
container build log says which factory and why. That happens in these cases:

- **The factory name doesn't say what it builds**, including a factory of your own. Name the factory
  after its transport. Or tag it `swoole_bundle.unmanaged_factory` yourself, with `returnType` set to
  the transport class and `factoryMethod` set to `createTransport`.
- **The transport that the factory builds is `final` or abstract**, so no proxy can extend it.

A `readonly` factory or transport is not a problem. The bundle generates a `readonly` proxy or wrapper
for it.

The bundle leaves `sync://` and `in-memory://` shared on purpose, and logs nothing for them. The sync
transport keeps nothing between calls. The in-memory transport exists to keep what was sent.

If a transport stays shared, define one transport for each consumer, all with the same DSN. The queue is
still shared:

```yaml
framework:
    messenger:
        transports:
            default: '%env(MESSENGER_TRANSPORT_DSN)%'
            default_2: '%env(MESSENGER_TRANSPORT_DSN)%'
```

> [!TIP]
> Each consumer holds its own instance of every stateful service it uses, such as a Doctrine
> connection. If you limit connections with `swoole.platform.coroutines.doctrine_processor_config`, allow
> at least one connection for each consumer in the group. Otherwise the consumers wait for each other's
> connections and take turns instead of running at once.

### Handle many messages at once in one consumer

A consumer handles one message at a time. While a handler waits for a slow API, every message behind it waits too.
With Symfony 8.2 or later and coroutines on, one consumer can handle many messages at once. Set the limit with the
`--concurrency` option of `messenger:consume`:

```yaml
swoole:
    platform:
        coroutines:
            enabled: true
    task_worker:
        commands:
            - 'messenger:consume default --concurrency=40 --memory-limit=512M'
```

Each message is handled in a coroutine of its own. A handler that waits for I/O lets the other messages run, so a few
slow messages don't hold up the rest. At 40 messages in progress, the consumer stops fetching until one of them ends.

The consumer itself stays in one coroutine. It fetches the messages, acknowledges, rejects and retries them there, and
dispatches Messenger's worker events there.

The option comes from Symfony, which handles the messages in child processes and needs `amphp/parallel` for that. In a
task worker with coroutines on, the bundle replaces the child processes with coroutines, and you need no extra
package. Everywhere else, such as in a terminal, `--concurrency` keeps working the way Symfony documents it.

Compared with [listing the same consumer several times](#run-several-consumers-of-one-queue):

| | `--concurrency=40` | The same consumer listed 40 times |
| --- | --- | --- |
| Symfony version | 8.2 or later | Any that the bundle supports |
| Loops that poll the queue | 1 | 40 |
| Connections that poll the queue | 1 | Up to 40 |

Before you raise the concurrency, check these points:

- **Allow enough service instances.** Each message in progress takes its own instance of every stateful service it
  uses, such as a Doctrine connection. With a Doctrine transport on the same connection, the consumer takes one more.
  If you limit instances with `max_service_instances` or `doctrine_processor_config`, set the limits to at least the
  concurrency plus one. With a lower limit, handlers wait for each other's instances.
- **Allow enough database connections.** `--concurrency=40` can open 41 connections in each task worker that runs the
  consumer. Compare that, times the number of replicas, with the limit of your database server.
- **On OpenSwoole, keep `swoole.platform.coroutines.max_concurrency` above the concurrency**, if you set it. In task
  workers it is OpenSwoole's own limit on coroutines.
- **Only waiting is concurrent.** A handler that computes, or that calls a function Swoole doesn't hook, blocks every
  other message of the task worker.
- **Messages finish in any order.** Don't use the option for a queue whose messages depend on their order.
- **Every message in progress is finished on a stop.** Set `worker_max_wait_time` high enough for the slowest one.
- **`--fetch-size` is 1 unless you set it.** See [Fetch more messages at once](#fetch-more-messages-at-once).

#### Fetch more messages at once

`--fetch-size` is the number of messages that the consumer asks the transport for in one call. Symfony's own default
is the concurrency. In a task worker with coroutines on, the default is 1, whatever the transport.

The consumer takes a new message as soon as there is room for one, so a fetch size of 1 doesn't limit how many
messages run at once. It limits how many messages the consumer holds without working on them. No other consumer can
take those, and what happens to them when the consumer stops depends on the transport:

| Transport | Messages fetched and not started when the consumer stops | A higher `--fetch-size` |
| --- | --- | --- |
| Doctrine | Wait for `redeliver_timeout`, one hour by default | Saves queries |
| Redis | Come back at once to a consumer with the same `consumer` name. Any other consumer waits for `redeliver_timeout`, one hour by default | Saves round trips |
| AMQP | Go back to the queue when the connection closes | Has an effect only with `prefetch_count` |
| Amazon SQS | Wait for the visibility timeout | Rarely helps, since the transport already fetches 9 messages at a time and gives back the ones it still holds |
| Beanstalkd | None, it always fetches one | Has no effect |

Raise the value for a queue of many short messages, where fetching takes a large part of the time:

```yaml
swoole:
    task_worker:
        commands:
            - 'messenger:consume redis --concurrency=40 --fetch-size=20 --memory-limit=512M'
```

## How the two modes differ

Whether `swoole.platform.coroutines.enabled` is on decides how the bundle runs the commands:

| | Coroutines on | Coroutines off |
| --- | --- | --- |
| Commands in one task worker | One or more | Exactly one |
| The task worker's start hook | Starts each command in a coroutine and returns | Runs the command, and returns only when the command ends |
| Tasks from the [task transport](swoole-task-symfony-messenger-transport.md) | Served | Not served while the command runs |
| The task worker's own lifecycle callbacks | Fire | Don't fire until the command ends |
| Who tells the commands to stop | The task worker itself | An HTTP worker |
| How a command learns that it must stop | A signal delivered by a watchdog coroutine, or `StopCheck` | `StopCheck` only |
| `worker_max_request` | Safe | Refused |

Use coroutines on where you can. Coroutines off exists because one consumer in each process is a valid
shape, but the command has fewer ways to learn that it must stop. See [Stopping](#stopping).

## Stopping

Understand how the commands stop before you deploy them.

Signals don't reach a command inside a Swoole worker. Swoole handles the worker signals itself. A pcntl
handler that a worker registers reports success and then never runs, because Swoole's own event loop
takes the signal. `Symfony\Component\Console\Application` registers such a handler for every command that
implements `SignalableCommandInterface`, and `messenger:consume` depends on it. Nothing warns you: the
command runs until the manager kills it.

The bundle doesn't run the commands through `Application::run()`, which is where that handler is
registered. It calls `Command::run()` directly and delivers the stop in another way:

1. A worker learns that the server is stopping, and raises a flag in shared memory.
2. With coroutines on, a watchdog coroutine next to each command reads the flag every 100 ms. When the
   flag is up, the watchdog calls the command's own `handleSignal()`. For `messenger:consume`, that call
   reaches `Worker::stop()`, the same as a real `SIGTERM`.
3. Any command can also read the flag from its own loop, through [`StopCheck`](#check-for-a-stop-with-stopcheck).
   With coroutines off there is no watchdog, so `StopCheck` is the only way.

### Coroutines on: the task worker raises the flag

With coroutines on, the task worker is back in its event loop while the commands run. Its own
`onWorkerExit` callback fires within milliseconds after the server is asked to stop, while the commands
still run:

```mermaid
sequenceDiagram
    participant M as Manager process
    participant T as Task worker
    participant W as Watchdog coroutine
    participant C as Command coroutine
    M->>T: stop or reload
    T->>T: onWorkerExit raises the stop flag
    W->>W: reads the flag, every 100 ms
    W->>C: handleSignal(SIGTERM)
    C-->>T: finishes its current work and returns
    T->>T: onWorkerStop, after every command returned
```

In one measured shutdown, `onWorkerExit` fired at 4.009 s, the command stopped at 4.083 s, and
`onWorkerStop` fired at 4.084 s. The flag must come from `onWorkerExit`. `onWorkerStop` fires only after
the commands have returned, which is what the flag must cause.

HTTP workers never raise the flag in this mode. An HTTP worker that `worker_max_request` recycles leaves
through the same callbacks as one that stops with the server. It also fires `onWorkerExit` while its
event loop still holds a timer, such as the HMR timer. If HTTP workers raised the flag, every recycle
would stop every command, and nothing would start them again.

### Coroutines off: an HTTP worker raises the flag

With coroutines off, the command blocks its task worker, which never returns to its event loop. Swoole
delivers lifecycle callbacks through that loop, so the task worker hears nothing, `onWorkerExit` and
`onWorkerStop` included. An HTTP worker is the only process that hears the server stop:

```mermaid
sequenceDiagram
    participant M as Manager process
    participant H as HTTP worker
    participant F as Stop flag in shared memory
    participant C as Command that blocks the task worker
    M->>H: stop
    H->>F: raises the flag in onWorkerExit or onWorkerStop
    C->>F: StopCheck shouldStop(), between units of work
    F-->>C: true
    C->>C: returns
    C->>M: the task worker stops itself
```

The HTTP worker raises the flag in `onWorkerStop`. It raises it earlier, in `onWorkerExit`, if a timer in
its event loop makes that callback fire. The master process allocates the flag before it forks the
workers, so every worker reads the same memory, and nothing has to reach the blocked task worker.

### Make your command stoppable

What your command must do depends on the command and on the mode:

| Command | Coroutines on | Coroutines off |
| --- | --- | --- |
| `messenger:consume` | Works as it is | Works as it is |
| Implements `SignalableCommandInterface` | Works as it is | Must read `StopCheck` |
| Subscribes to no signals | Must read `StopCheck` | Must read `StopCheck` |

The details behind the table:

- **`messenger:consume`** stops in both modes. The bundle listens to Messenger's `WorkerRunningEvent`,
  which fires between messages, and stops the consumer when `StopCheck` says so. The message in flight
  is finished and acknowledged first.
- **A command that implements `SignalableCommandInterface`** gets `SIGTERM` from the watchdog, if it
  subscribes to it. Otherwise it gets the first signal it subscribes to.
- **A command that subscribes to no signals** gets a warning in the log when the watchdog has nothing to
  deliver. It must read `StopCheck` from its own loop.

> [!WARNING]
> A command that never learns about the stop runs until `swoole.http_server.settings.worker_max_wait_time`
> expires, and then the manager kills it. If you can't add `StopCheck` to a command, don't run it with
> coroutines off.

### Check for a stop with `StopCheck`

`SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\StopCheck` works in every mode, because it needs
nothing from the worker. Inject it, and call `shouldStop()` between units of work:

```php
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\StopCheck;

final class RunProjectionsCommand extends Command
{
    public function __construct(
        private readonly ProjectionEngine $engine,
        private readonly StopCheck $stopCheck,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        while (!$this->stopCheck->shouldStop()) {
            $this->engine->runOnce();
        }

        return self::SUCCESS;
    }
}
```

`shouldStop()` returns `true` in these cases:

- The server is stopping or reloading.
- Another command in the same task worker has ended, and the group is stopping so that the worker can
  restart. With coroutines on, this is the only way that a command without signals learns about it.

The container has `StopCheck` whether or not you configure commands, so the same command runs unchanged
under a supervisor. There `shouldStop()` always returns `false`, and the command stops on `SIGTERM`
through its own signal handling, which works outside a Swoole worker.

Call `shouldStop()` as often as you like. It reads shared memory and costs almost nothing.

A loop that dispatches an event of its own between units of work can work like `messenger:consume`: add
a listener to that event that calls `StopCheck` and stops the loop.

## Memory limits and restarts

A memory limit such as `--memory-limit` frees memory only when the process that leaked it ends. When a
command returns, the bundle stops its task worker, and Swoole's manager process forks a new one. The new
task worker starts the command again. A supervisor restart has the same effect.

```mermaid
flowchart TD
    A["The commands of a group return"] --> B{"Is the server stopping?"}
    B -- yes --> C["The task worker stops with the server"]
    B -- no --> D{"Did the group run for 1 second or more?"}
    D -- yes --> E["The bundle stops the task worker"]
    E --> F["The manager forks a new task worker, which starts the commands"]
    D -- no --> G["The bundle logs a critical error and stops the server with a non-zero exit code"]
```

Plan for these consequences:

- **The limit applies to the whole process.** `memory_get_usage()` doesn't know which coroutine
  allocated what. Three commands in one task worker with `--memory-limit=512M` each all stop at 512 MB
  in total. Divide the budget across the group.
- **A group restarts together.** When one command of a group ends, the bundle asks the others to stop, and
  restarts the task worker once they have. No sibling dies in the middle of a message, but one command's
  memory limit restarts the whole group.
- **A group that ends in under one second stops the server.** The bundle treats it as broken, not as
  finished. It logs a critical error and shuts the server down with a non-zero exit code, so the
  container's supervisor decides about a restart. Without this check, a typo in a command line would
  fork new task workers in a loop for as long as the server runs. A command line that names no command
  ends this way. So does a command that throws at once.

A command that throws is logged as an error with its command line. A command that returns is logged at
`info` level with its exit code.

## `worker_max_request`

`swoole.http_server.settings.worker_max_request` restarts HTTP workers after a number of requests. It
doesn't restart task workers.

- **With coroutines on, it is safe.** HTTP workers never raise the stop flag in this mode, so their
  restarts leave the commands alone.
- **With coroutines off, the bundle refuses it.** A blocked task worker learns about a stop only from an
  HTTP worker that raises the flag on its way out. An HTTP worker that `worker_max_request` restarts
  leaves the same way, and nothing tells the two apart. Every restart would stop the commands for good.
  The bundle refuses the combination when it compiles the container. If the value comes from an
  environment variable, it refuses it when the server starts.

To use `worker_max_request` with task worker commands, turn on coroutines. Otherwise set it to `0`.

## Reloads

A reload replaces the task workers together with the HTTP workers. These actions trigger a reload:

- The `swoole:server:reload` command.
- A reload through the API server.
- Hot module reload (HMR).
- A `SIGUSR1` signal to the server.

The bundle asks the commands in the old task workers to stop, the same way as on shutdown. The new task
workers start the commands again. Reload the server to put new code into a consumer without stopping the
server.

A stop raised by a worker applies only to the generation of workers that it belongs to. That keeps the
stop of the old workers from reaching the new ones. A task worker that restarts because its commands
ended declares its exit a retirement. The new task worker forked in its place then starts its commands
instead of stopping them.

## Sharing task workers with the task transport

With coroutines on, a task worker that runs commands still serves tasks. The
[task transport](swoole-task-symfony-messenger-transport.md) works in the same process.

> [!CAUTION]
> Don't combine commands with coroutines off and the task transport. A command with coroutines off
> blocks its task worker, which never reads its task queue. Swoole still sends tasks to that worker. The
> messages wait, and run only when the command returns, if it ever does.

A command in a task worker can send a message to the task transport. Swoole allows `Server::task()` only
in an HTTP worker, so the bundle forwards the message to an HTTP worker, which creates the task. See
[sending messages from a task worker](swoole-task-symfony-messenger-transport.md#send-messages-from-a-task-worker).

## Output, logs and other settings

Keep these points in mind when you run commands in task workers:

- **Set `swoole.http_server.settings.worker_max_wait_time`** high enough for the slowest command to finish
  its current work. Swoole's default is 3 seconds. After that, the manager kills the workers.
- **HMR can stay on.** The commands survive the reloads that HMR triggers. The bundle stops the HMR timer
  when a worker is asked to exit, so HTTP workers still exit as soon as they are idle, and don't wait for
  the long `worker_max_wait_time` that the commands need.
- **Output** of each command goes to the standard output of the server, through a stream of its own. The
  verbosity options `-v`, `-vv`, `-vvv` and `-q` in the command line work, and so does `--ansi`.
- **Commands run non-interactively.** No terminal is attached, so a question gets its default answer.
- **Console events don't fire.** The bundle calls `Command::run()`, not `Application::run()`, so
  listeners to `ConsoleCommandEvent`, `ConsoleTerminateEvent` and `ConsoleErrorEvent` don't run for
  these commands.
- **Every replica runs every command.** Three pods run three copies of each command. That is usually right
  for a messenger consumer, and rarely right for a job that must run only once.
- **Log records don't say which command wrote them.** A group shares one process, so two projection
  runners that differ only in a `--group` option look the same in the log. Set
  `swoole.platform.logging.worker_context` to `true` to add the command, the worker and the coroutine
  to every record. See
  [worker, coroutine and command on every log record](swoole-logging-context.md).

## Requirements

The feature needs these packages and settings:

- `symfony/framework-bundle`, which provides the console `Application` that finds the commands. Without
  it, the container doesn't compile.
- `swoole.platform.coroutines.enabled: true`, for more than one command in a task worker.
- On OpenSwoole, the `openswoole/core` package. On Swoole, you need nothing more.

The [installation steps](getting-started.md) already ask for `openswoole/core`. This feature is the one
that needs it:

```sh
composer require openswoole/core
```

The bundle runs a group behind a `WaitGroup`. OpenSwoole ships that class in `openswoole/core`, not in
the extension. Without the package, the task worker fails as soon as it starts:

```
PHP Fatal error: Uncaught Error: Class "OpenSwoole\Core\Coroutine\WaitGroup" not found
```

The manager forks a new task worker, which fails the same way, for as long as the server runs. Swoole
ships `Swoole\Coroutine\WaitGroup` in the extension.
