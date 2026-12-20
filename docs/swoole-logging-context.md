# Tell log lines apart by worker, coroutine and command

The server writes one log from many processes at once. Inside each process, many coroutines write at the same
time. The lines of one request or one message therefore arrive mixed with the lines of all the others, and
nothing on a line says who wrote it.

The bundle can add three fields to the `extra` of every Monolog record: the worker, the coroutine and the
console command. With them, you can filter the log down to one process, one unit of work or one command.

## Turn on the fields

1. Set `swoole.platform.logging.worker_context` to `true`:

    ```yaml
    # config/packages/swoole.yaml
    swoole:
      platform:
        logging:
          worker_context: true
    ```

2. Restart the server.

The setting is off by default. Monolog's default `LineFormatter` prints `extra` on every line, so turning it on
changes what every line of an existing log looks like.

With the default `LineFormatter`, a record now looks like this:

```
[2026-08-31T14:56:28+00:00] app.WARNING: Something happened. [] {"worker":"task-0","cid":8,"command":"messenger:consume default"}
```

## What the fields contain

The bundle adds a field only when it has a value. It does not write an empty field. A line from a plain console
run therefore carries no `worker` and no `cid`.

| Field | Value | Left out when |
| --- | --- | --- |
| `worker` | `web-0` to `web-N` for an HTTP worker, `task-0` to `task-N` for a task worker | The process is not a worker: the master process, or a console command |
| `cid` | The id of the coroutine that wrote the line | The line was written outside a coroutine |
| `command` | The console command the line belongs to | No command started the code that wrote the line, for example during an HTTP request |

## How the workers are numbered

Swoole numbers the task workers after the HTTP workers. The bundle subtracts the number of HTTP workers, so the
first task worker is always `task-0`. For example, with four HTTP workers, Swoole's worker 4 is `task-0`.

The bundle reads the number of HTTP workers from the running server, which takes it from
`swoole.http_server.settings.worker_count`. The task workers use the same numbers to pick their group of
commands. `task-1` therefore always runs the second group in `swoole.task_worker.commands`. See
[long-running commands in task workers](swoole-task-worker-commands.md).

## What the command field records

The `command` field depends on where the code runs:

| Where the code runs | What `command` contains |
| --- | --- |
| A command in a task worker | The full command line, as configured in `swoole.task_worker.commands` |
| A command from the console, such as `bin/console messenger:consume` under a process supervisor | The command name only |
| A coroutine that a command started | The command that started it |
| An HTTP worker | Nothing. The field is left out. |

A task worker command is recorded whole, so two runners that differ only in an option, such as
`--group=open_banking`, show different values. A console command is recorded by name only. A command line typed
at a shell can contain a token or a private path, and the field goes on every line the command writes.

A consumer that handles each message in a coroutine of its own still shows `messenger:consume`. An HTTP worker
shows no command, although every worker is forked from a master that runs `swoole:server:run`. The bundle clears
that command when the worker starts.

To find the command of a coroutine, the bundle walks up the chain of parent coroutines, at most 16 levels. A
coroutine does not inherit the context of its parent, so the command is stored in the coroutine that runs the
command and found from its children.

## Why fields and not a log file per worker

A task worker runs a whole group of commands side by side, so a file per worker cannot tell two of its commands
apart. It also cannot follow one request through the lines of one worker. Three fields in `extra` answer both
questions, and log shippers already index `extra`.

## See also

- [Long-running commands in task workers](swoole-task-worker-commands.md)
- [Configuration reference](configuration-reference.md)
