# Architecture

This page explains how the bundle is put together: what runs where, how a request gets from Swoole to your
controller, and where to look when you want to change something. To set up a development environment and run the
tests, read [CONTRIBUTING.md](../CONTRIBUTING.md).

- [Processes](#processes)
- [Starting a server](#starting-a-server)
- [A request, from Swoole to the kernel and back](#a-request-from-swoole-to-the-kernel-and-back)
- [Handlers are decorated, not configured](#handlers-are-decorated-not-configured)
- [Swoole and OpenSwoole](#swoole-and-openswoole)
- [State between requests](#state-between-requests)
- [Coroutines](#coroutines)
- [Task workers and Messenger](#task-workers-and-messenger)
- [The other sockets and processes](#the-other-sockets-and-processes)
- [Where things are](#where-things-are)
- [Tests](#tests)
- [Making a change](#making-a-change)

## Processes

One console command starts the server, and the server is a set of processes:

- The **master process** accepts connections and passes each request to a worker.
- The **manager process** forks the workers and the task workers, and replaces any that exits.
- The **workers** handle the requests. Each one runs your Symfony application, and keeps it in memory from one request
  to the next.
- The **task workers** run Swoole tasks, if the `task_worker` section configures any. The bundle uses them for its
  Messenger transport and for long-running console commands.

```mermaid
flowchart TB
    cmd["bin/console swoole:server:run: boots the kernel"] -->|"becomes"| master["master process: accepts connections"]
    master --> manager["manager process"]
    manager -->|forks| w1["worker 1: your application"]
    manager -->|forks| w2["worker 2: your application"]
    manager -->|forks| t1["task worker: Messenger, commands"]
    master -.->|"passes requests"| w1
    master -.->|"passes requests"| w2
```

The command boots the Symfony kernel once, before the server starts. Every worker is forked from that process. A
worker starts with the kernel booted and the container built, so it only has to handle requests.

A forked worker also keeps every class that the command loaded before the fork. A worker can't load a new version of
such a class. A change to it takes effect only after a restart of the server. [Hot module reload](hot-module-reload.md)
explains which changes a reload applies, and `swoole:server:watch` in [Console commands](console-commands.md) restarts
the server when a file changes.

## Starting a server

`swoole:server:run` runs the server in the foreground, and `swoole:server:start` runs it in the background. Both
commands share [`ServerExecutionCommand`](../src/Bridge/Symfony/Bundle/Command/ServerExecutionCommand.php), which
takes these steps:

```mermaid
flowchart LR
    A["HttpServerConfiguration is filled"] --> B["HttpServerFactory makes the server"]
    B --> C["configurators register callbacks"]
    C --> D["bootable services boot the kernel"]
    D --> E["HttpServer::start()"]
```

1. It fills [`HttpServerConfiguration`](../src/Server/HttpServerConfiguration.php) from the bundle configuration and
   the command's options.
2. [`HttpServerFactory`](../src/Server/HttpServerFactory.php) makes the Swoole `Server`, for the main socket and, if
   it's enabled, for the API server's socket.
3. The **configurators** set up the server. Every service that implements
   [`Configurator`](../src/Server/Configurator/Configurator.php) is tagged `swoole_bundle.server_configurator`. Most of
   them register one Swoole callback each. For example, `WithRequestHandler` registers `on('request')`,
   `WithWorkerStartHandler` registers `on('workerStart')`, and `WithTaskHandler` registers `on('task')`. They are all
   in [`src/Server/Configurator`](../src/Server/Configurator).
4. The **bootable services** boot. Every service that implements [`Bootable`](../src/Server/Runtime/Bootable.php) is
   tagged `swoole_bundle.bootable_service` and gets the runtime configuration. The kernel boots when
   [`HttpKernelRequestHandler`](../src/Bridge/Symfony/HttpKernel/HttpKernelRequestHandler.php) boots.
5. The command calls `start()` on [`HttpServer`](../src/Server/HttpServer.php), the bundle's wrapper around the Swoole
   server. `start()` returns only when the server stops.

## A request, from Swoole to the kernel and back

`on('request')` calls the service registered as [`RequestHandler`](../src/Server/RequestHandler/RequestHandler.php).
Its method is `handle(Request $request, Response $response)`, and it gets Swoole's own request and response objects.
The service is a chain of decorators. Each handler does its part and calls the next one:

```mermaid
flowchart LR
    S(["Swoole: on('request')"]) --> CL[ConcurrencyLimiting]
    CL --> XD[AttachXdebug]
    XD --> CR[ContextReleasing]
    CR --> SF[AdvancedStaticFilesServer]
    SF --> TP[TrustAllProxies]
    TP --> EX[ExceptionRequestHandler]
    EX --> K[HttpKernelRequestHandler]
    K --> SY(["Symfony kernel"])
```

The table lists the handlers from the outside in:

| Handler | Present when | What it does |
|---|---|---|
| [`ConcurrencyLimitingRequestHandler`](../src/Server/RequestHandler/ConcurrencyLimitingRequestHandler.php) | Coroutines are on, with `max_concurrency` set | Lets at most `max_concurrency` requests run in a worker. It queues the rest, and answers 503 when more than `max_queued_requests` wait. |
| [`AttachXdebugRequestHandler`](../src/Bridge/Xdebug/AttachXdebugRequestHandler.php) | Step debugging is configured | Opens an Xdebug session for the request. Read [Step debugging with Xdebug](swoole-xdebug.md). |
| [`ContextReleasingHttpKernelRequestHandler`](../src/Bridge/Symfony/HttpKernel/ContextReleasingHttpKernelRequestHandler.php) | Coroutines are on | Gives the request's service instances back to their pools when its coroutine ends. Read [Coroutines](#coroutines). |
| [`AdvancedStaticFilesServer`](../src/Server/RequestHandler/AdvancedStaticFilesServer.php) | `static.strategy` is `advanced`, the default outside `prod` | Serves files from the public directory. |
| [`TrustAllProxiesRequestHandler`](../src/Bridge/Symfony/HttpFoundation/TrustAllProxiesRequestHandler.php) | `trust_all_proxies_handler` is on | Trusts the address that the request came from as a proxy. |
| [`ExceptionRequestHandler`](../src/Server/RequestHandler/ExceptionRequestHandler.php) | Always | Turns an exception from an inner handler into a response, through the configured [`ExceptionHandler`](../src/Server/RequestHandler/ExceptionHandler). |
| [`HttpKernelRequestHandler`](../src/Bridge/Symfony/HttpKernel/HttpKernelRequestHandler.php) | Always | Runs the kernel. |

`HttpKernelRequestHandler` is where Swoole meets Symfony. It takes these steps:

```mermaid
sequenceDiagram
    participant S as Swoole
    participant H as HttpKernelRequestHandler
    participant K as Symfony kernel
    S->>H: Swoole request
    H->>H: RequestFactory makes a HttpFoundation Request
    H->>K: handle(Request)
    K-->>H: Response
    H->>S: ResponseProcessor chain writes status, headers and body
    H->>K: terminate(), after the response is sent
```

1. A [`RequestFactory`](../src/Bridge/Symfony/HttpFoundation/RequestFactory.php) makes a HttpFoundation `Request` from
   Swoole's request. `CloudFrontRequestFactory` decorates the factory when `cloudfront_proto_header_handler` is on.
2. The kernel handles the request.
3. A [`ResponseProcessor`](../src/Bridge/Symfony/HttpFoundation/ResponseProcessor.php) chain writes the HttpFoundation
   `Response` into Swoole's response. `ResponseHeadersAndStatusProcessor` writes the status and the headers, and
   `EndResponseProcessor` writes the body. A `StreamedResponse` goes through `StreamedResponseProcessor` instead,
   which writes each chunk as the callback produces it.
4. The handler terminates the kernel, so the `kernel.terminate` listeners run after the response is sent.

`swoole:server:profile` wraps the whole chain in `LimitedRequestHandler`, which stops the server after a given number
of requests.

## Handlers are decorated, not configured

The request handler isn't the only chain. Every Swoole callback has an interface and a service of its own:
`WorkerStartHandler`, `WorkerStopHandler`, `WorkerExitHandler`, `WorkerErrorHandler`, `TaskHandler`,
`TaskFinishedHandler`, `ServerStartHandler` and others, in [`src/Server`](../src/Server). A feature that needs a
callback decorates its service in the container.

The decorators keep the features independent of each other. For example, HMR decorates `WorkerStartHandler` to start
watching files, and coroutines decorate it to lift the runtime's coroutine limit. Neither of them knows about the
other.

The decoration priority sets the order, and a lower priority is further out. `ConcurrencyLimitingRequestHandler` has
-3000, so it's outside everything. `TrustAllProxiesRequestHandler` has -10, so it sits next to the kernel. Before you
add a handler, read the priorities of its neighbours in
[`SwooleExtension`](../src/Bridge/Symfony/Bundle/DependencyInjection/SwooleExtension.php). The comment next to each
priority usually says why the handler is where it is.

Some lifecycle handlers also dispatch Symfony events, such as `WorkerStartedEvent`. The events are in
[`src/Bridge/Symfony/Event`](../src/Bridge/Symfony/Event). An application can listen to them instead of decorating a
handler.

## Swoole and OpenSwoole

The bundle supports both extensions. Code that calls the extension directly goes through the interfaces in
[`src/Common/Adapter`](../src/Common/Adapter). [`Swoole`](../src/Common/Adapter/Swoole.php) covers timers, coroutine
IDs, contexts and hook flags, and `WaitGroup` covers waiting for coroutines. Each extension has an implementation, in
[`src/Bridge/Swoole`](../src/Bridge/Swoole) and [`src/Bridge/OpenSwoole`](../src/Bridge/OpenSwoole).
[`SystemSwooleFactory`](../src/Bridge/CommonSwoole/SystemSwooleFactory.php) picks the implementation for the loaded
extension. Both extensions register the same `Swoole\Server` class names, so the bundle uses the server classes
directly.

When the two extensions behave differently, the difference belongs in the adapter. A feature test that runs on both
extensions shows the difference, because CI runs every test on each extension.

## State between requests

A worker keeps everything in memory between requests, including what the previous request left in your services.

Without coroutines, a worker handles one request at a time, and Symfony's own reset is enough. The bundle requires
worker mode: `APP_RUNTIME_MODE` with `worker=1`. In worker mode, the kernel resets every service tagged `kernel.reset`
before the next request. Those are the services that implement `ResetInterface`.

Any other state that a service keeps stays from one request to the next. Your application has to watch for that
state. For example, a service that caches the current user in a property serves the next request with the previous
user, unless it implements `ResetInterface`.

## Coroutines

> [!WARNING]
> Coroutines are alpha and not ready for production.

With `platform.coroutines.enabled`, a worker runs each request in a coroutine of its own, and it runs many of them at
the same time. When one coroutine waits for I/O, Swoole switches to another. Resetting services between requests is
no longer enough, because the requests no longer come one after another. They run side by side. The bundle does four
things about that. [How coroutines work](coroutines.md) explains them for users.

- **Stateful services get an instance per coroutine.**
  [`StatefulServicesPass`](../src/Bridge/Symfony/Bundle/DependencyInjection/CompilerPass/StatefulServicesPass.php)
  replaces every service that it knows to be stateful with a generated proxy. The proxy forwards each call to the
  instance that a [service pool](../src/Bridge/Symfony/Container/ServicePool) assigns to the calling coroutine.

  A service counts as stateful when any of these is true:
  - It implements `ResetInterface`.
  - It's on the bundle's list of services that Symfony and the bundle know about, such as `request_stack`, `router`
    and `logger`.
  - It's tagged `swoole_bundle.stateful_service`.
  - It's listed in `stateful_services`.
  - A compile processor marks it. The [Doctrine compile processor](../src/Bridge/Doctrine/DoctrineProcessor.php)
    covers connections and entity managers.

  The proxies are generated in [`src/Bridge/Symfony/Container/Proxy`](../src/Bridge/Symfony/Container/Proxy). A proxy
  is a subclass of the proxied class, so [z-engine](https://github.com/lisachenko/z-engine) removes `final` from the
  proxied classes at runtime.

  ```mermaid
  flowchart LR
      A["coroutine A"] --> P["proxy of the stateful service"]
      B["coroutine B"] --> P
      P -->|"A's calls"| IA["instance 1"]
      P -->|"B's calls"| IB["instance 2"]
      IA -.- Pool[("service pool")]
      IB -.- Pool
  ```

- **Instances go back when the coroutine ends.**
  [`ContextReleasingHttpKernelRequestHandler`](../src/Bridge/Symfony/HttpKernel/ContextReleasingHttpKernelRequestHandler.php)
  registers a `Co::defer()` through [`CoWrapper`](../src/Bridge/Symfony/Container/CoWrapper.php). The deferred call
  resets the coroutine's instances and returns them to their pools. If your application starts a coroutine itself,
  start it with `CoWrapper::go()` for the same reason.
- **The container builds a service only once.** The compiled container extends
  [`BlockingContainer`](../src/Bridge/Symfony/Container/BlockingContainer.php), which builds services under a mutex.
  [`Modifier`](../src/Bridge/Symfony/Container/Modifier/Modifier.php) rewrites the generated container's factories to
  match. Without the mutex, two coroutines that ask for a service that does I/O while it's built would both build it.
- **The kernel is cloned.** The kernel that serves requests is a clone that shares the container. The clone is made by
  [`KernelCloner`](../src/Bridge/Symfony/HttpKernel/KernelCloner.php) and
  [`CoroutinesSupportingKernel`](../src/Bridge/Symfony/Kernel/CoroutinesSupportingKernel.php), and it's proxied too.
  Symfony's reset between requests then doesn't reset services that another coroutine uses.

These four measures don't cover a service that the bundle doesn't know to be stateful. Such a service stays shared by
all the coroutines of a worker. When one coroutine waits for I/O, another one can overwrite what the first one left in
the service. That's the race condition that keeps coroutines in alpha. [Turn on coroutines](coroutines-setup.md) shows
how to mark your stateful services.

## Task workers and Messenger

The `swoole://task` Messenger transport runs messages in task workers. Read
[Messenger on task workers](swoole-task-symfony-messenger-transport.md) to use it. A message takes this path:

```mermaid
sequenceDiagram
    participant W as worker
    participant TW as task worker
    participant Bus as message bus
    W->>W: SwooleServerTaskSender
    W->>TW: Server::task(envelope)
    W-->>W: goes on with the request
    TW->>TW: on('task'), TaskHandler chain
    TW->>Bus: SwooleServerTaskTransportHandler dispatches the envelope
    Bus-->>TW: your message handler runs
```

1. [`SwooleServerTaskSender`](../src/Bridge/Symfony/Messenger/SwooleServerTaskSender.php) calls Swoole's
   `Server::task()` from the worker that handles the request.
2. A task worker receives the message in `on('task')`, which calls the `TaskHandler` chain.
3. In the chain, [`SwooleServerTaskTransportHandler`](../src/Bridge/Symfony/Messenger/SwooleServerTaskTransportHandler.php)
   dispatches the envelope to the message bus. Decorators around it log exceptions and reset services between
   messages.

Task workers can also run long-running console commands, such as `messenger:consume`. A `WorkerStartHandler`
decorator in [`src/Bridge/Symfony/TaskWorker`](../src/Bridge/Symfony/TaskWorker) starts them. Read
[Commands in task workers](swoole-task-worker-commands.md).

## The other sockets and processes

The server runs more than the workers:

- **The API server** ([`src/Server/Api`](../src/Server/Api)) listens on a socket of its own and has a request handler
  of its own. It answers with the server's status and metrics, and it reloads the workers or shuts the server down
  over HTTP. `swoole:server:status` uses the API server. `swoole:server:reload` and `swoole:server:stop` send a signal
  to the process in the pid file instead.
- **The liveness endpoint** ([`src/Server/Health`](../src/Server/Health)) runs in a process of its own, which the bundle
  adds to the server. It answers while every worker is busy. Read [Liveness endpoint](swoole-health.md).
- **The WebSocket port** ([`src/WebSocket`](../src/WebSocket)) is one more listener of the same server, which stays
  the extension's HTTP server. The listener has callbacks of its own:
  [`WebSocketServer`](../src/WebSocket/Server/WebSocketServer.php) sends an upgrade request through the same
  `RequestHandler` chain as any request, keeps the connections of its worker, and calls the application's handlers.
  Frames are sent with `Server::send()`, packed by the [`WebSocketFrames`](../src/Common/Adapter/WebSocketFrames.php)
  adapter. Read [WebSocket server](websocket.md).
- **Hot module reload** ([`src/Server/Runtime/HMR`](../src/Server/Runtime/HMR)) watches files from a worker, and
  reloads the workers when a file changes. **`swoole:server:watch`**
  ([`src/Server/Runtime/Watch`](../src/Server/Runtime/Watch)) restarts the whole server from outside instead. Read
  [Hot module reload](hot-module-reload.md).
- **Sessions** in a Swoole table ([`src/Server/Session`](../src/Server/Session)) are shared by all the workers. The
  master process allocates their memory before it forks. Read [Sessions in shared memory](swoole-session.md).

## Where things are

| Directory | What's in it |
|---|---|
| [`src/Server`](../src/Server) | The server itself, independent of Symfony: the configuration, the configurators, the handler interfaces, the request handlers, the API server, health, HMR and sessions. |
| [`src/Common`](../src/Common) | The adapter interfaces for the two extensions, and system information. |
| [`src/Bridge/Swoole`](../src/Bridge/Swoole), [`src/Bridge/OpenSwoole`](../src/Bridge/OpenSwoole), [`src/Bridge/CommonSwoole`](../src/Bridge/CommonSwoole) | The adapters' implementations, and the factory that picks one. |
| [`src/Bridge/Symfony/Bundle`](../src/Bridge/Symfony/Bundle) | The bundle: [`Configuration`](../src/Bridge/Symfony/Bundle/DependencyInjection/Configuration.php) with the configuration tree, [`SwooleExtension`](../src/Bridge/Symfony/Bundle/DependencyInjection/SwooleExtension.php) with what each option registers, the compiler passes, the console commands, and [`services.php`](../src/Bridge/Symfony/Bundle/Resources/config/services.php) with the services that every application gets. |
| [`src/Bridge/Symfony/HttpFoundation`](../src/Bridge/Symfony/HttpFoundation), [`src/Bridge/Symfony/HttpKernel`](../src/Bridge/Symfony/HttpKernel) | Converting requests and responses, and running the kernel. |
| [`src/Bridge/Symfony/Container`](../src/Bridge/Symfony/Container) | Coroutine support in the container: proxies, service pools and the blocking container. |
| [`src/Bridge/Symfony/*`](../src/Bridge/Symfony), the rest | Integrations with one Symfony component each, such as Messenger, Twig, Security, Mailer, Cache and the web profiler. Most of them make the component safe with coroutines. |
| [`src/Bridge/Doctrine`](../src/Bridge/Doctrine), [`src/Bridge/Monolog`](../src/Bridge/Monolog), [`src/Bridge/Log`](../src/Bridge/Log) | Doctrine with coroutines, the logging context, and the access log. |
| [`src/Bridge/Blackfire`](../src/Bridge/Blackfire), [`src/Bridge/Tideways`](../src/Bridge/Tideways), [`src/Bridge/Xdebug`](../src/Bridge/Xdebug) | Profiling, APM and step debugging. |
| [`src/WebSocket`](../src/WebSocket) | The WebSocket port: the handler interfaces an application implements, and in `Server` the port's callbacks, its connections and the table of them that the workers share. |
| [`src/Component`](../src/Component), [`src/Coroutine`](../src/Coroutine) | Building blocks: mutexes and queues that work with coroutines, and a coroutine pool. |

## Tests

The bundle has unit tests and feature tests:

- **Unit tests** are in [`tests/Unit`](../tests/Unit), in the same directories as the classes they test. They use
  PHPUnit with Prophecy, and some of them use MySQL.
- **Feature tests** are in [`tests/Feature`](../tests/Feature). Most of them start a real server as a subprocess of the
  test application in [`tests/Fixtures/Symfony`](../tests/Fixtures/Symfony), send it requests, and check the answers or
  the output. They extend [`ServerTestCase`](../tests/Fixtures/Symfony/TestBundle/Test/ServerTestCase.php):
  - `createConsoleProcess()` runs a console command of the test application.
  - `self::port()` gives the test a port of its own.
  - `runAsCoroutineAndWait()` runs the client side in a coroutine.
- **Each configuration that the feature tests need is an environment** of the test application. An environment is a
  directory in [`tests/Fixtures/Symfony/app/config`](../tests/Fixtures/Symfony/app/config), such as `coroutines`,
  `session_pdo` or `task_worker_messenger`, with the bundle configuration in its `swoole.php`. A test picks an
  environment by passing `APP_ENV` to `createConsoleProcess()`. The controllers, commands and services that the tests
  call are in [`tests/Fixtures/Symfony/TestBundle`](../tests/Fixtures/Symfony/TestBundle).

## Making a change

Each kind of change has a usual place:

- **A new option** goes into [`Configuration`](../src/Bridge/Symfony/Bundle/DependencyInjection/Configuration.php).
  [`SwooleExtension`](../src/Bridge/Symfony/Bundle/DependencyInjection/SwooleExtension.php) turns it into services, and
  the [configuration reference](configuration-reference.md) documents it.
- **New behaviour around requests, workers or tasks** is usually a decorator of one of the handler interfaces. It's
  registered with a priority in `SwooleExtension`.
- **Code that has to look at the application's services** is a compiler pass in
  [`CompilerPass`](../src/Bridge/Symfony/Bundle/DependencyInjection/CompilerPass). It's registered in
  [`SwooleBundle`](../src/Bridge/Symfony/Bundle/SwooleBundle.php).
- **A difference between Swoole and OpenSwoole** goes behind the adapter in [`src/Common/Adapter`](../src/Common/Adapter).
- **A fix** comes with a test that fails without it. Write a unit test where the logic allows it. Write a feature test
  with an environment of its own where the bug only shows on a running server.
