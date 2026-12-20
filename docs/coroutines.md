# How coroutines work in the bundle

> [!WARNING]
> Coroutines are **alpha** and not ready for production. The bundle cannot yet protect your application from race
> conditions between requests. [Why coroutines are alpha](#why-coroutines-are-alpha) explains the risk.

This page explains what changes when you turn on `swoole.platform.coroutines.enabled`. It covers how a worker runs
several requests at once, why that breaks services that keep state, and what the bundle does about it. To turn
coroutines on, follow [Turn on coroutines](coroutines-setup.md).

## A coroutine pauses while it waits for I/O

A coroutine is a function that can pause in the middle and continue later, inside one PHP process. With coroutines on,
the server runs each request in a coroutine of its own. The bundle also turns on the extension's runtime hooks
(`hook_flags`), which make the I/O functions of PHP coroutine-aware. When a request sends a database query or an HTTP
call, its coroutine pauses until the answer arrives. While it waits, the worker runs another coroutine. Your code
stays ordinary, synchronous PHP. Nothing in it says `await`.

Without coroutines, a worker handles one request at a time. A request that waits for the database keeps the whole
worker waiting:

```mermaid
sequenceDiagram
    participant A as Request A
    participant W as Worker
    participant DB as Database
    participant B as Request B
    A->>W: arrives
    B->>W: arrives, waits for the worker
    W->>DB: query for A
    Note over W: the worker waits and does nothing
    DB-->>W: result for A
    W-->>A: response
    W->>DB: query for B
    DB-->>W: result for B
    W-->>B: response
```

With coroutines, the worker starts request B while request A waits for its result:

```mermaid
sequenceDiagram
    participant A as Request A
    participant W as Worker
    participant DB as Database
    participant B as Request B
    A->>W: arrives, coroutine 1 starts
    W->>DB: query for A
    Note over W: coroutine 1 pauses
    B->>W: arrives, coroutine 2 starts
    W->>DB: query for B
    Note over W: coroutine 2 pauses
    DB-->>W: result for A, coroutine 1 continues
    W-->>A: response
    DB-->>W: result for B, coroutine 2 continues
    W-->>B: response
```

The gain is largest for applications that spend most of a request waiting for databases and other services. Code
that only computes does not pause, so a CPU-bound request still holds the worker until it ends.

## Requests that share a worker share its services

A worker keeps the Symfony container in memory from one request to the next. Every service in it is one object, which
every request of that worker uses. Some services keep request data in their properties: the request stack, the
router's request context, the translator's locale, the security token, an entity manager's unit of work.

Without coroutines, these services are not a problem. Requests come one after another, and Symfony resets the
services between them, as [State between requests](architecture.md#state-between-requests) describes.

With coroutines, requests run side by side, so there is no moment between them for a reset. Request A writes its
locale into the translator, pauses for a query, and request B writes its own locale into the same translator. When A
continues, it renders its page in B's language. The bundle calls a service that keeps state between requests a
stateful service.

## Each coroutine gets its own instance of a stateful service

The bundle replaces each stateful service it knows about with a proxy. A proxy is a generated subclass of the
service's class, so it fits every type declaration the service fits. The proxy keeps no state. It forwards each method
call to the instance that belongs to the calling coroutine, and it takes that instance from a service pool:

```mermaid
flowchart LR
    C1["Coroutine 1 (request A)"] --> P["Proxy of the translator"]
    C2["Coroutine 2 (request B)"] --> P
    C3["Coroutine 3 (request C)"] --> P
    P --> SP["Service pool"]
    SP --> I1["Instance 1, assigned to coroutine 1"]
    SP --> I2["Instance 2, assigned to coroutine 2"]
    SP --> I3["Instance 3, assigned to coroutine 3"]
    SP --> F["Free instances, kept for later coroutines"]
```

The other services keep their references to the proxy, and nothing in your code changes. Each pool belongs to one
worker. Instances are never shared between workers.

### An instance lives as long as its coroutine

The pool assigns an instance to a coroutine at the first call the coroutine makes through the proxy. The coroutine
keeps that instance until it ends:

```mermaid
sequenceDiagram
    participant C as Coroutine
    participant P as Proxy
    participant S as Service pool
    participant I as Instance
    C->>P: first call to the service
    P->>S: get the instance of this coroutine
    S-->>P: a free instance, or a new one from the container
    P->>I: forward the call
    C->>P: later calls
    P->>I: forward to the same instance
    Note over C,I: the coroutine ends
    S->>I: reset, then check that it is still usable
    S->>S: keep it as free, or drop it
```

When the coroutine ends, the pool gives the instance back:

1. The pool runs the service's resetter on the instance. For a service that implements `ResetInterface`, that is its
   `reset()` method.
2. If the service has a stability checker, the checker decides whether the instance is still usable. The bundle's own
   checker rejects an entity manager that an exception closed.
3. The pool keeps the instance as a free instance for the next coroutine. It drops the instance instead if the
   checker rejected it, or if the pool already keeps as many free instances as its idle limit allows.

A coroutine that never calls a service never takes an instance of it. A health probe that does not touch the
database does not take a database connection from the pool.

[`ContextReleasingHttpKernelRequestHandler`](../src/Bridge/Symfony/HttpKernel/ContextReleasingHttpKernelRequestHandler.php)
starts this step for every request. It registers a `Co::defer()` callback through
[`CoWrapper`](../src/Bridge/Symfony/Container/CoWrapper.php), and the extension runs that callback when the request's
coroutine ends. Task workers do the same for each task. A `messenger:consume` loop runs many messages in one
coroutine, so the bundle resets its pools between messages instead.

Each pool also has a limit on how many instances can be in use at once. When a coroutine asks for an instance and the
pool is at its limit, the coroutine waits until another coroutine gives one back.

### The bundle protects the container and the kernel as well

Two more changes keep the container itself safe:

- The compiled container extends
  [`BlockingContainer`](../src/Bridge/Symfony/Container/BlockingContainer.php), which builds each service under a
  lock. Loading a class file is I/O, so without the lock two coroutines could each build their own copy of a shared
  service.
- The kernel that handles requests is a clone that shares the container. The kernel is proxied too, so Symfony's reset
  at the start of a request does not reset services that another coroutine is using.

The [coroutines section of the architecture overview](architecture.md#coroutines) lists the classes involved.

## Which services the bundle proxies

The bundle decides which services are stateful when it compiles the container, in
[`StatefulServicesPass`](../src/Bridge/Symfony/Bundle/DependencyInjection/CompilerPass/StatefulServicesPass.php). It
proxies these services:

- Every service tagged `kernel.reset`. Symfony adds the tag to every autoconfigured service that implements
  `Symfony\Contracts\Service\ResetInterface`. A service whose `kernel.reset` tags all set `on_shutdown: only` is not
  proxied for them, because Symfony runs those methods only when the kernel shuts down.
- The services that the bundle knows to be stateful:
  - Symfony services such as `request_stack`, `router`, `logger`, `translator`, `security.token_storage` and the
    data collectors of the profiler.
  - Doctrine's DBAL connections and entity managers, through the bundle's
    [`DoctrineProcessor`](../src/Bridge/Doctrine/DoctrineProcessor.php).
  - Services of Twig, Monolog, Form, Security, Messenger, Mailer, HttpClient, Mercure, the web profiler, the cache
    and the event dispatcher, through the bundle's other compile processors.
- The services that you mark as stateful. [Mark your stateful services](coroutines-setup.md#mark-your-stateful-services)
  shows the three ways to do it.

To see the result for your application, run `bin/console swoole:debug:service-pools`.

## Why coroutines are alpha

The bundle proxies only the services it knows to be stateful. Every other service stays one object that all the
coroutines of a worker share. If such a service keeps request data in a property, two requests can mix their data:

```mermaid
sequenceDiagram
    participant A as Coroutine A
    participant S as Shared service
    participant DB as Database
    participant B as Coroutine B
    A->>S: set currentUser to alice
    A->>DB: query
    Note over A: A pauses, B runs
    B->>S: set currentUser to bob
    DB-->>A: result
    A->>S: read currentUser
    S-->>A: bob
```

Coroutine A continues with bob's data and answers alice's request with it. Nothing reports the mistake: no exception,
no log entry, no warning. The same code is correct without coroutines, and it can pass every test that sends one
request at a time.

Today, finding these services is up to you. Look for a service that writes a property while it handles a request, and
mark it as stateful. A solution that protects applications from these race conditions is being developed. Until it is
ready, don't use coroutines in production.

The [demo project](https://github.com/symfony-swoole/swoole-bundle-symfony-demo) runs with coroutines on and shows what
a shared service does under concurrent requests.

## Why the bundle needs FFI and z-engine

A proxy is a subclass of the service's class. PHP does not let a class extend a `final` class, and many libraries
declare their services `final`. The bundle uses [`lisachenko/z-engine`](https://github.com/lisachenko/z-engine) to
remove the `final` flag from those classes at runtime, before it loads their proxies. z-engine changes the PHP
engine's own structures through the FFI extension, so coroutines need both.

This approach works for `final` classes in code that you don't control, such as vendor libraries. No better approach
has been found so far. Changing engine structures at runtime is one more reason the feature is alpha.

A `readonly` class needs no change. PHP lets a `readonly` class extend a `readonly` class, so the bundle generates a
`readonly` proxy for it.

## Limits that keep a worker within its resources

Each coroutine, waiting request and pooled instance holds memory, and a pooled database connection holds a session on
the database server. Five settings under `swoole.platform.coroutines` limit them:

| Setting | What it limits | Default | What it protects against |
| --- | --- | --- | --- |
| `max_coroutines` | Coroutines in a process, as the extension's `max_coroutine` setting | `100000` | A process that starts coroutines until it runs out of memory |
| `max_concurrency` | Requests that an HTTP worker runs at once. The others wait for a turn, in the order they came. | no limit | More requests in flight than the database or the worker's memory can handle |
| `max_queued_requests` | Requests that wait for a turn. The worker answers any request over this limit with `503` and `Retry-After: 1`. | the value of `max_concurrency` | A worker that accepts requests past saturation until `memory_limit` stops it |
| `max_service_instances` | Instances of one service that coroutines use at once. A coroutine over the limit waits. | `max_concurrency`, or `max_coroutines` if `max_concurrency` is not set | One instance per coroutine, which can mean thousands of connections |
| `max_idle_service_instances` | Free instances that a pool keeps after coroutines give them back | no limit | Database sessions that stay open for nothing after a burst of requests |

`max_queued_requests` works only together with `max_concurrency`. A waiting request holds about 90 KiB on Swoole and
145 KiB on OpenSwoole before the application touches it. In task workers, `max_concurrency` stays OpenSwoole's own
limit on how many tasks run at once. Swoole has no such limit for task workers.

[Limit concurrency](coroutines-setup.md#limit-concurrency) and
[Limit idle instances](coroutines-setup.md#limit-idle-instances-and-dispose-of-dropped-ones) show how to set them. The
[configuration reference](configuration-reference.md#coroutines) lists every option.
