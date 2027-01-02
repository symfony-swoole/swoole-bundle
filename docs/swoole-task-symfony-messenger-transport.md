# Send Messenger messages to task workers

The bundle ships a Symfony Messenger transport, `swoole://task`, that hands a message to one of the
server's task workers. The HTTP worker that dispatches the message goes on with its request at once,
and a task worker runs the message handler.

The transport needs no broker and no extra process. The trade-off is that messages live only in the
memory of one server. Read [Decide whether the task transport fits](#decide-whether-the-task-transport-fits)
before you route production work to it.

## Configure the transport

1. Turn on task workers. Set `swoole.task_worker.settings.worker_count` to a number, or to `auto` for
   one task worker per CPU core:

    ```yaml
    # config/packages/swoole.yaml
    swoole:
        task_worker:
            settings:
                worker_count: auto
    ```

    The default is `null`, which starts no task workers.

2. Install Symfony Messenger:

    ```sh
    composer require symfony/messenger
    ```

3. Add a transport with the DSN `swoole://task`, and route your messages to it:

    ```yaml
    # config/packages/messenger.yaml
    framework:
        messenger:
            transports:
                swoole: swoole://task
            routing:
                App\Message\SendWelcomeEmail: swoole
    ```

    The transport name, `swoole` here, is your choice. To send every message to task workers, route
    `'*'` to it instead of a class name.

4. Write the message class and its handler as the
   [Symfony Messenger documentation](https://symfony.com/doc/current/messenger.html) describes.

5. Restart the server, so that it starts the task workers.

The [`swoole-bundle-symfony-demo`](https://github.com/symfony-swoole/swoole-bundle-symfony-demo)
application has a working setup. Its `/messenger` page dispatches a message that a task worker handles.

> [!IMPORTANT]
> Don't run `messenger:consume` for this transport. The transport has no receiver, and
> `messenger:consume` fails with `ReceiverNotAvailableException`. The task workers are the consumers.

## What happens to a message

The transport handles a message in these steps:

1. Your code dispatches the message in an HTTP worker. The sender passes the envelope to Swoole's
   `Server::task()`, and the dispatch returns.
2. Swoole hands the envelope to a free task worker.
3. In the task worker, the bundle resets the services that Symfony resets between requests, the ones
   tagged `kernel.reset`. Set `swoole.task_worker.services.reset_handler` to `false` to skip this.
4. The bundle dispatches the envelope to the message bus with a `ReceivedStamp`. The stamp makes the
   bus run your handler in the task worker instead of sending the message again.
5. If `swoole.platform.coroutines.enabled` is `true`, each message runs in a coroutine of its own. The
   bundle returns the pooled service instances when the message is done.

The transport doesn't use Messenger's serializer. Swoole passes the envelope to the task worker with
PHP's own `serialize()`. Your message needs no serializer configuration, but it must survive
`serialize()`: no closures, no resources, and no anonymous classes.

## Handle failures

A handler that throws doesn't stop the task worker. The bundle logs the exception at `critical` level
on the `swoole` channel, as `Task worker exception: <message>`. The task worker then takes the next
message.

The transport has no retry and no failure transport. Symfony runs those from the events of a
`messenger:consume` worker, and this transport has no such worker. A message whose handler throws is
lost.

To retry failed messages, route them to a transport with a queue, such as Doctrine, AMQP or Redis. Then
consume that transport with `messenger:consume`. You can run `messenger:consume` inside the server's
task workers too, as [long-running commands in task workers](swoole-task-worker-commands.md) describes.

## Decide whether the task transport fits

Use the task transport for work that you can lose, or that you can repeat from somewhere else. It fits
these cases:

- Local development and tests.
- Work that one server produces and handles itself, such as a notification sent after a request.
- Workloads where a lost message costs little.

Use a queue transport instead in these cases:

- Several hosts must share the messages. The task transport never sends a message to another server.
- A message must survive a restart. A message waits in the server's memory until a task worker takes it.
  Nothing writes it to disk, so a crash or a forced stop loses it.
- A message needs retries or a failure transport.

## Send messages from a task worker

Swoole allows `Server::task()` only in an HTTP worker, but message handlers of this transport, and
[long-running commands in a task worker](swoole-task-worker-commands.md), run in task workers. When code
in a task worker dispatches a message routed to `swoole://task`, the sender doesn't call `Server::task()`.
It wraps the envelope and sends it to a randomly chosen HTTP worker with `Server::sendMessage()`. The
HTTP worker receives it in the `pipeMessage` event and creates the task from there.

The nested message stays asynchronous, with these differences from a message dispatched in an HTTP
worker:

- A different task worker may take it than the one that dispatched it.
- It doesn't run inside the context of the handler that dispatched it, so it doesn't share that
  handler's transaction or middleware state.
- If Swoole can't deliver the message to the HTTP worker, the sender throws
  `TaskForwardingFailedException`, and the dispatching handler fails.

The bundle registers the `pipeMessage` event only when task workers are enabled. To handle your own pipe
messages, decorate the `SwooleBundle\SwooleBundle\Server\PipeMessageHandler\PipeMessageHandler` service
and pass messages you don't recognise to the decorated handler.

## Related pages

- [Long-running commands in task workers](swoole-task-worker-commands.md) runs `messenger:consume` and
  other commands inside the server.
- The [architecture overview](architecture.md) shows where the transport sits in the server.
