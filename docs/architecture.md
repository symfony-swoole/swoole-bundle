# Architecture

How the bundle is put together: what runs where, how a request gets from Swoole to your controller, and where to look
when you want to change something. For setting up a development environment and running the tests, see
[CONTRIBUTING.md](../CONTRIBUTING.md).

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

A Swoole HTTP server is a set of processes started from one console command:

- the **master**, which accepts connections and passes requests on;
- the **manager**, which forks the workers and replaces one that exits;
- the **workers**, which handle the requests - each runs your Symfony application, and keeps it in memory from one
  request to the next;
- the **task workers**, if the `task_worker` section configures any, which run Swoole tasks - the bundle uses them for its Messenger
  transport and for long-running console commands.

The Symfony kernel is booted once, in the command, before the server starts. Every worker is forked from that process,
so it starts with the kernel booted and the container built, and only has to handle requests. The other side of that:
whatever a class loaded before the fork is fixed in every worker, which is why a code change needs a server restart
(see [Hot Module Reload](hot-module-reload.md) and `swoole:server:watch` in [Console commands](console-commands.md)).

## Starting a server

`swoole:server:run` and `swoole:server:start` (in the foreground and daemonised) share
[`ServerExecutionCommand`](../src/Bridge/Symfony/Bundle/Command/ServerExecutionCommand.php). It:

1. fills [`HttpServerConfiguration`](../src/Server/HttpServerConfiguration.php) from the bundle configuration and the
   command's options;
2. makes the Swoole `Server` with [`HttpServerFactory`](../src/Server/HttpServerFactory.php), for the main socket and,
   if enabled, the API server's;
3. hands it to the **configurators**: every service implementing
   [`Configurator`](../src/Server/Configurator/Configurator.php) is tagged `swoole_bundle.server_configurator` and
   gets the server to set up. Most of them register one Swoole callback each - `WithRequestHandler` registers
   `on('request')`, `WithWorkerStartHandler` registers `on('workerStart')`, `WithTaskHandler` registers `on('task')`,
   and so on, all in [`src/Server/Configurator`](../src/Server/Configurator);
4. boots every **bootable** service: those implementing [`Bootable`](../src/Server/Runtime/Bootable.php), tagged
   `swoole_bundle.bootable_service`, get the runtime configuration. Booting
   [`HttpKernelRequestHandler`](../src/Bridge/Symfony/HttpKernel/HttpKernelRequestHandler.php) is what boots the
   kernel;
5. calls `start()` on [`HttpServer`](../src/Server/HttpServer.php), the bundle's wrapper around the Swoole server,
   which returns only when the server stops.

## A request, from Swoole to the kernel and back

`on('request')` calls the service registered as
[`RequestHandler`](../src/Server/RequestHandler/RequestHandler.php): `handle(Request $request, Response $response)`,
with Swoole's own request and response. That service is a chain of decorators. From the outside in:

| Handler | Present when | What it does |
|---|---|---|
| [`ConcurrencyLimitingRequestHandler`](../src/Server/RequestHandler/ConcurrencyLimitingRequestHandler.php) | coroutines with `max_concurrency` | Lets at most `max_concurrency` requests run in a worker; queues the rest, and answers 503 past `max_queued_requests` |
| [`AttachXdebugRequestHandler`](../src/Bridge/Xdebug/AttachXdebugRequestHandler.php) | step debugging is configured | Opens an xdebug session for the request ([docs](swoole-xdebug.md)) |
| [`ContextReleasingHttpKernelRequestHandler`](../src/Bridge/Symfony/HttpKernel/ContextReleasingHttpKernelRequestHandler.php) | coroutines | Gives the request's service instances back to their pools when its coroutine ends ([Coroutines](#coroutines)) |
| [`AdvancedStaticFilesServer`](../src/Server/RequestHandler/AdvancedStaticFilesServer.php) | `static.strategy: advanced` (the default outside prod) | Serves files from the public directory |
| [`TrustAllProxiesRequestHandler`](../src/Bridge/Symfony/HttpFoundation/TrustAllProxiesRequestHandler.php) | `trust_all_proxies_handler` | Trusts the address the request came from as a proxy |
| [`ExceptionRequestHandler`](../src/Server/RequestHandler/ExceptionRequestHandler.php) | always | Turns an exception from inside into a response, through the configured [`ExceptionHandler`](../src/Server/RequestHandler/ExceptionHandler) |
| [`HttpKernelRequestHandler`](../src/Bridge/Symfony/HttpKernel/HttpKernelRequestHandler.php) | always | Runs the kernel |

`HttpKernelRequestHandler` is where Swoole meets Symfony:

1. a [`RequestFactory`](../src/Bridge/Symfony/HttpFoundation/RequestFactory.php) makes a HttpFoundation `Request` from
   Swoole's (`CloudFrontRequestFactory` decorates it for `cloudfront_proto_header_handler`);
2. the kernel handles it;
3. a [`ResponseProcessor`](../src/Bridge/Symfony/HttpFoundation/ResponseProcessor.php) chain writes the HttpFoundation
   `Response` into Swoole's: status and headers (`ResponseHeadersAndStatusProcessor`), then the body
   (`EndResponseProcessor`). A `StreamedResponse` goes through `StreamedResponseProcessor` instead, which writes it in
   chunks as the callback produces them;
4. the kernel is terminated, so `kernel.terminate` listeners run after the response has been sent.

`swoole:server:profile` wraps the whole chain in `LimitedRequestHandler`, which stops the server after a given number of
requests.

## Handlers are decorated, not configured

The request handler is not the only chain. Every Swoole callback has an interface and a service of its own -
`WorkerStartHandler`, `WorkerStopHandler`, `WorkerExitHandler`, `WorkerErrorHandler`, `TaskHandler`,
`TaskFinishedHandler`, `ServerStartHandler` and the rest, in [`src/Server`](../src/Server) - and a feature that needs one
decorates it in the container. That keeps features independent of each other: HMR decorates `WorkerStartHandler` to
start watching files, coroutines decorate it to lift the runtime's coroutine limit, and neither knows about the other.

The order is the decoration priority. A lower priority is further out: `ConcurrencyLimitingRequestHandler` is
registered at -3000 to be outside everything, `TrustAllProxiesRequestHandler` at -10 to sit next to the kernel. When
you add a handler, read the priorities of its neighbours in
[`SwooleExtension`](../src/Bridge/Symfony/Bundle/DependencyInjection/SwooleExtension.php) and the comment next to each,
which usually says why it is where it is.

Some lifecycle handlers also dispatch Symfony events (`WorkerStartedEvent` and others in
[`src/Bridge/Symfony/Event`](../src/Bridge/Symfony/Event)), for applications that want to react without decorating.

## Swoole and OpenSwoole

The bundle supports both extensions. Code that calls the extension directly goes through the interfaces in
[`src/Common/Adapter`](../src/Common/Adapter) - [`Swoole`](../src/Common/Adapter/Swoole.php) for timers, coroutine ids,
contexts, hook flags and the like, `WaitGroup` - with an implementation for each extension in
[`src/Bridge/Swoole`](../src/Bridge/Swoole) and [`src/Bridge/OpenSwoole`](../src/Bridge/OpenSwoole).
[`SystemSwooleFactory`](../src/Bridge/CommonSwoole/SystemSwooleFactory.php) picks the one for the loaded extension.
Both register the same `Swoole\Server` class names, so the server classes themselves are used directly.

When the two behave differently, the difference belongs in the adapter, and a feature test that runs on both shows it:
CI runs every test on each extension.

## State between requests

A worker keeps everything in memory between requests, including what the previous request left in your services.
Without coroutines, a worker handles one request at a time, and Symfony's own reset does the job: in worker mode
(`APP_RUNTIME_MODE` with `worker=1`, which the bundle requires) the kernel resets every service tagged `kernel.reset` -
those implementing `ResetInterface` - before the next request. Anything else a service keeps stays from one request to
the next, which is what an application has to watch for.

## Coroutines

**Alpha, and not ready for production** - see the README. With `platform.coroutines.enabled`, a worker runs each
request in a coroutine of its own and many at once: when one waits for I/O, Swoole switches to another. Resetting
services between requests is no longer enough, because the requests are not between each other but beside each other.
The bundle does four things about that.

- **Stateful services get an instance per coroutine.**
  [`StatefulServicesPass`](../src/Bridge/Symfony/Bundle/DependencyInjection/CompilerPass/StatefulServicesPass.php)
  replaces every service it knows to be stateful with a generated proxy, and the proxy forwards each call to an
  instance from a [service pool](../src/Bridge/Symfony/Container/ServicePool) - the instance assigned to the calling
  coroutine. Stateful means: implementing `ResetInterface`, on its list of services Symfony and the bundle know about
  (`request_stack`, `router`, `logger` and others), tagged `swoole_bundle.stateful_service`, listed in
  `stateful_services`, or marked by a compile processor - the [Doctrine one](../src/Bridge/Doctrine/DoctrineProcessor.php)
  covers connections and entity managers. The proxies are generated in
  [`src/Bridge/Symfony/Container/Proxy`](../src/Bridge/Symfony/Container/Proxy), and since a proxy is a subclass,
  [z-engine](https://github.com/lisachenko/z-engine) removes `final` from the classes being proxied at runtime.
- **Instances go back when the coroutine ends.**
  [`ContextReleasingHttpKernelRequestHandler`](../src/Bridge/Symfony/HttpKernel/ContextReleasingHttpKernelRequestHandler.php)
  registers a `Co::defer()` through [`CoWrapper`](../src/Bridge/Symfony/Container/CoWrapper.php), which resets the
  coroutine's instances and returns them to their pools. A coroutine an application starts itself should be started
  with `CoWrapper::go()` for the same reason.
- **The container builds a service only once.** The compiled container extends
  [`BlockingContainer`](../src/Bridge/Symfony/Container/BlockingContainer.php), which builds services under a mutex, and
  [`Modifier`](../src/Bridge/Symfony/Container/Modifier/Modifier.php) rewrites the generated container's factories to
  match. Without it, two coroutines asking for a service that does I/O while it is built would both build it.
- **The kernel is cloned.** The kernel serving requests is a clone that shares the container
  ([`KernelCloner`](../src/Bridge/Symfony/HttpKernel/KernelCloner.php),
  [`CoroutinesSupportingKernel`](../src/Bridge/Symfony/Kernel/CoroutinesSupportingKernel.php)), and is itself proxied, so
  Symfony's between-request reset does not reset services another coroutine is using.

What this does not cover is a service the bundle does not know to be stateful: it stays shared by all the coroutines of
a worker, and when one waits for I/O, another can overwrite what it left in the service. That is the race condition the
README warns about. The configuration reference's
[coroutines section](configuration-reference.md#additional-info-for-coroutines-usage) has the user-facing details.

## Task workers and Messenger

The `swoole://task` Messenger transport ([docs](swoole-task-symfony-messenger-transport.md)) sends a message with
[`SwooleServerTaskSender`](../src/Bridge/Symfony/Messenger/SwooleServerTaskSender.php), which calls Swoole's
`Server::task()` from the worker handling the request. A task worker receives it in `on('task')`, which calls the
`TaskHandler` chain; [`SwooleServerTaskTransportHandler`](../src/Bridge/Symfony/Messenger/SwooleServerTaskTransportHandler.php)
dispatches the envelope to the message bus there, and decorators around it log exceptions and reset services between
messages.

Task workers can also run long-running console commands such as `messenger:consume`
([docs](swoole-task-worker-commands.md)), started from a `WorkerStartHandler` decorator in
[`src/Bridge/Symfony/TaskWorker`](../src/Bridge/Symfony/TaskWorker).

## The other sockets and processes

- **The API server** ([`src/Server/Api`](../src/Server/Api)) listens on a socket of its own, with a request handler
  of its own, and answers with the server's status and metrics, reloads the workers or shuts the server down over
  HTTP; `swoole:server:status` uses it. `swoole:server:reload` and `swoole:server:stop` signal the process in the pid
  file instead.
- **The health endpoint** ([`src/Server/Health`](../src/Server/Health), [docs](swoole-health.md)) runs in a process of
  its own added to the server, so it answers while every worker is busy.
- **Hot Module Reload** ([`src/Server/Runtime/HMR`](../src/Server/Runtime/HMR), [docs](hot-module-reload.md)) watches
  files from a worker and reloads the workers when one changes; **`swoole:server:watch`** ([`src/Server/Runtime/Watch`](../src/Server/Runtime/Watch))
  restarts the whole server from outside instead.
- **Sessions** in a Swoole table ([`src/Server/Session`](../src/Server/Session), [docs](swoole-session.md)) are shared by
  all the workers, through memory the master allocates before forking.

## Where things are

| Directory | What is in it |
|---|---|
| [`src/Server`](../src/Server) | The server itself, independent of Symfony: configuration, configurators, the handler interfaces and the request handlers, the API server, health, HMR, sessions |
| [`src/Common`](../src/Common) | The adapter interfaces for the two extensions, and system information |
| [`src/Bridge/Swoole`](../src/Bridge/Swoole), [`src/Bridge/OpenSwoole`](../src/Bridge/OpenSwoole), [`src/Bridge/CommonSwoole`](../src/Bridge/CommonSwoole) | Their implementations, and the factory choosing one |
| [`src/Bridge/Symfony/Bundle`](../src/Bridge/Symfony/Bundle) | The bundle: [`Configuration`](../src/Bridge/Symfony/Bundle/DependencyInjection/Configuration.php) (the config tree), [`SwooleExtension`](../src/Bridge/Symfony/Bundle/DependencyInjection/SwooleExtension.php) (what each option registers), the compiler passes, the console commands, and [`services.php`](../src/Bridge/Symfony/Bundle/Resources/config/services.php) with the services every application gets |
| [`src/Bridge/Symfony/HttpFoundation`](../src/Bridge/Symfony/HttpFoundation), [`src/Bridge/Symfony/HttpKernel`](../src/Bridge/Symfony/HttpKernel) | Converting requests and responses, and running the kernel |
| [`src/Bridge/Symfony/Container`](../src/Bridge/Symfony/Container) | Coroutine support in the container: proxies, service pools, the blocking container |
| [`src/Bridge/Symfony/*`](../src/Bridge/Symfony) (the rest) | Integrations with one Symfony component each: Messenger, Twig, Security, Mailer, Cache, the web profiler and others, mostly to make them safe with coroutines |
| [`src/Bridge/Doctrine`](../src/Bridge/Doctrine), [`src/Bridge/Monolog`](../src/Bridge/Monolog), [`src/Bridge/Log`](../src/Bridge/Log) | Doctrine with coroutines, the logging context, the access log |
| [`src/Bridge/Blackfire`](../src/Bridge/Blackfire), [`src/Bridge/Tideways`](../src/Bridge/Tideways), [`src/Bridge/Xdebug`](../src/Bridge/Xdebug) | Profiling, APM and step debugging |
| [`src/Component`](../src/Component), [`src/Coroutine`](../src/Coroutine) | Building blocks: coroutine-aware mutexes, queues, a coroutine pool |

## Tests

- **Unit tests** are in [`tests/Unit`](../tests/Unit), in the same directories as the classes they test. They use
  PHPUnit with Prophecy, and some use MySQL.
- **Feature tests** are in [`tests/Feature`](../tests/Feature). Most start a real server as a subprocess of the test
  application in [`tests/Fixtures/Symfony`](../tests/Fixtures/Symfony), send it requests, and check the answers or the
  output. They extend [`ServerTestCase`](../tests/Fixtures/Symfony/TestBundle/Test/ServerTestCase.php), whose
  `createConsoleProcess()` runs a console command of the test application, `self::port()` gives the test a port of
  its own, and `runAsCoroutineAndWait()` runs the client side in a coroutine.
- **Each configuration the feature tests need is an environment** of the test application: a directory in
  [`tests/Fixtures/Symfony/app/config`](../tests/Fixtures/Symfony/app/config) - `coroutines`, `session_pdo`,
  `task_worker_messenger` and many more - with the bundle configuration in its `swoole.php`. A test picks one by
  passing `APP_ENV` to `createConsoleProcess()`. The controllers, commands and services the tests call are in
  [`tests/Fixtures/Symfony/TestBundle`](../tests/Fixtures/Symfony/TestBundle).

## Making a change

- **A new option** goes into [`Configuration`](../src/Bridge/Symfony/Bundle/DependencyInjection/Configuration.php), is
  turned into services in [`SwooleExtension`](../src/Bridge/Symfony/Bundle/DependencyInjection/SwooleExtension.php),
  and is documented in the [configuration reference](configuration-reference.md).
- **New behaviour around requests, workers or tasks** is usually a decorator of one of the handler interfaces,
  registered with a priority in `SwooleExtension`.
- **Something that has to look at the application's services** is a compiler pass in
  [`CompilerPass`](../src/Bridge/Symfony/Bundle/DependencyInjection/CompilerPass), registered in
  [`SwooleBundle`](../src/Bridge/Symfony/Bundle/SwooleBundle.php).
- **A difference between Swoole and OpenSwoole** goes behind the adapter in [`src/Common/Adapter`](../src/Common/Adapter).
- **A fix** comes with a test that fails without it: a unit test where the logic allows, a feature test with an
  environment of its own where it only shows on a running server.
