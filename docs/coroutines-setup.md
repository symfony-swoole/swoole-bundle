# Turn on coroutines

> [!WARNING]
> Coroutines are **alpha** and not ready for production. All the coroutines of a worker share every service that the
> bundle does not know to be stateful. Concurrent requests can overwrite each other's data in such a service, and
> nothing reports it. [How coroutines work](coroutines.md#why-coroutines-are-alpha) explains the risk. The configuration and the
> implementation can change in later releases.

This guide turns on coroutines in a Symfony application that already runs on the bundle, and shows how to make its
services safe for them. Coroutines work in the HTTP workers and in the task workers. For what coroutines change and why,
read [How coroutines work](coroutines.md).

## Install z-engine and FFI

The bundle removes the `final` flag from the classes it proxies at runtime, with
[`lisachenko/z-engine`](https://github.com/lisachenko/z-engine). z-engine needs the PHP FFI extension.

1. Install the FFI extension. In the official PHP Docker images, install the `libffi` development package, then run
   `docker-php-ext-install ffi`.
2. Install z-engine:

   ```shell
   composer require lisachenko/z-engine
   ```

The releases of z-engine have no engine definitions for Linux on arm64 (aarch64), which includes Docker on Apple
silicon. On that platform, require the branch of your PHP version until the next release:

- `lisachenko/z-engine:8.4.x-dev` for PHP 8.4
- `lisachenko/z-engine:8.5.x-dev` for PHP 8.5
- `lisachenko/z-engine:8.6.x-dev` for PHP 8.6

If your application requires `swoole-bundle/z-engine`, replace it with `lisachenko/z-engine`. The bundle does not need
that fork any more.

If you turn on coroutines without z-engine, the container does not compile and reports
`Please install lisachenko/z-engine to use coroutines`.

## Change the application kernel

Make your kernel use the `SwooleBundle\SwooleBundle\Bridge\Symfony\Kernel\CoroutinesSupportingKernel` trait and
implement `Symfony\Component\HttpKernel\CacheWarmer\WarmableInterface`.

- The trait stops the kernel from resetting its state when the bundle clones it. It also sets the container's base class
  to `BlockingContainer` and installs the container changes that coroutines need.
- The bundle uses `WarmableInterface` to patch the kernel's container during cache warmup.

Since Symfony 8.1, `Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait` declares its own `initializeContainer()` and
`getContainerBaseClass()`, which collide with the methods of the trait. If your kernel uses both traits, choose the
methods of `CoroutinesSupportingKernel`. They still call the same `Kernel` methods that `MicroKernelTrait` calls:

```php
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\CacheWarmer\WarmableInterface;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Kernel\CoroutinesSupportingKernel;

final class Kernel extends BaseKernel implements WarmableInterface
{
    use CoroutinesSupportingKernel;
    use MicroKernelTrait {
        CoroutinesSupportingKernel::initializeContainer insteadof MicroKernelTrait;
        CoroutinesSupportingKernel::getContainerBaseClass insteadof MicroKernelTrait;
    }
}
```

The same code compiles on Symfony 7.4, 8.1 and 8.2. PHP accepts an `insteadof` rule for a method that
`MicroKernelTrait` does not declare.

## Turn on coroutines in the configuration

Set `swoole.platform.coroutines.enabled` to `true`:

```yaml
# config/packages/swoole.yaml
swoole:
  platform:
    coroutines:
      enabled: true
```

The bundle then turns on the extension's runtime hooks, so I/O pauses the coroutine instead of the worker. It also
replaces every stateful service that it knows about with a proxy. If your application uses Doctrine, also install the
resetter bundle, as [Use Doctrine with the bundle](swoole-doctrine.md#use-doctrine-with-coroutines) describes.

## Mark your stateful services

The bundle proxies the services that it knows to be stateful. [Which services the bundle
proxies](coroutines.md#which-services-the-bundle-proxies) lists them. Any other service that writes request data into
a property needs a proxy too, or concurrent requests overwrite each other's data. Look for these services in your own
code and in the bundles you use, and mark each one in one of three ways.

### List them in the configuration

Add the service ids to `swoole.platform.coroutines.stateful_services`:

```yaml
swoole:
  platform:
    coroutines:
      enabled: true
      stateful_services:
        - App\Service\CurrentUserHolder
        - some_bundle.stateful_service
```

### Tag them

Tag the service `swoole_bundle.stateful_service`. The tag also takes attributes that tune the service's pool:

```yaml
services:
  App\Service\CurrentUserHolder:
    tags: [{ name: swoole_bundle.stateful_service, limit: 20, idle_limit: 2 }]
```

The tag takes these attributes:

| Attribute | What it sets |
| --- | --- |
| `limit` | How many instances coroutines can use at once. The default is `max_service_instances`. |
| `idle_limit` | How many free instances the pool keeps. The default is `max_idle_service_instances`. |
| `resetter` | The id of a service that resets an instance. See [Reset pooled services](#reset-pooled-services). |
| `initializer` | The id of a service that prepares an instance each time the pool assigns it to a coroutine. |
| `reset_on_each_request` | Keeps a service without a pool in Symfony's own reset. See [Reset pooled services](#reset-pooled-services). |

### Mark them from a compile processor

A compile processor marks services from code. Use one when you need to decide at compile time which services to
proxy, or to add the bundle's tags to services of other bundles. The bundle runs compile processors in
`StatefulServicesPass`, near the end of the container compilation.

1. Write a class that implements
   `SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor`.
   Its `process()` method gets two arguments:
   - The `ContainerBuilder`. Use it as in any compiler pass.
   - The proxifier. Call its `proxifyService()` method with a service id to proxy that service. Its optional
     second argument is the name of a method of the service, such as `reset`, that resets an instance when a
     coroutine returns it to the pool. It is a method name, not a service id. To reset with a resetter service,
     tag the service with a `resetter` instead of calling `proxifyService()`.

   ```php
   <?php

   declare(strict_types=1);

   namespace App\DependencyInjection;

   use App\Service\SleepingCounter;
   use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor;
   use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\ServiceProxifier;
   use Symfony\Component\DependencyInjection\ContainerBuilder;

   final class SleepingCounterCompileProcessor implements CompileProcessor
   {
       public function process(ContainerBuilder $container, ServiceProxifier $proxifier): void
       {
           // Listing SleepingCounter in stateful_services has the same effect.
           $proxifier->proxifyService(SleepingCounter::class);
       }
   }
   ```

2. Register the class in `swoole.platform.coroutines.compile_processors`:

   ```yaml
   swoole:
     platform:
       coroutines:
         compile_processors:
           - App\DependencyInjection\SleepingCounterCompileProcessor
           - class: App\DependencyInjection\OtherProcessor
             priority: 10
             config: { some_option: true }
   ```

   The bundle passes the `config` array to the processor's constructor. Processors with a higher `priority` run
   first. The bundle's own processors have priority `0` and run before yours of the same priority, so give a
   processor a positive priority to run it before them.

> [!NOTE]
> Either tag a service or call `proxifyService()` for it, never both. The bundle proxies tagged services after the
> compile processors run. A service proxied twice stops the compilation with
> `Service "..." is already proxified and must not be proxified again`.

## Handle final and readonly services

A proxy is a subclass of the service it wraps, so the bundle has to be able to extend the service's class.

- **`final` classes:** the bundle removes the `final` flag at runtime, through z-engine, before it loads their proxies.
  You don't need to do anything.
- **`readonly` classes:** the bundle generates a proxy that is `readonly` too, because PHP lets only a `readonly`
  class extend a `readonly` class. The service's properties stay readonly, and `ReflectionClass::isReadOnly()` still
  returns `true` for it. A readonly proxy keeps in constants what an ordinary proxy keeps in static properties, and it
  reads the service's public properties by value. Writing a property through the proxy fails the same way it fails on
  the service.

Readonly does not mean stateless. A readonly property can hold a mutable object. If that object is not a service of
its own, the readonly service is the only thing the bundle can pool. A `CurlHandle` in an HTTP client is the typical
case:

```php
final readonly class ApiClient
{
    private CurlHandle $handle;

    public function __construct()
    {
        $this->handle = curl_init();
    }
}
```

List `ApiClient` in `stateful_services`, or tag it `swoole_bundle.stateful_service`, and each coroutine gets its own
`ApiClient` with its own curl handle. The mutable object can also be a service that the bundle already pools, such as
an entity manager. In that case, the readonly service is safe to share and needs no proxy.

## Use the special tags

The bundle reads six tags. Use them to tell the bundle how to handle a service in coroutines:

| Tag | Use it for |
| --- | --- |
| `swoole_bundle.stateful_service` | A service that needs an instance per coroutine. |
| `swoole_bundle.decorated_stateful_service` | A decorator whose decorated service needs an instance per coroutine. |
| `swoole_bundle.safe_stateful_service` | A resettable service that is safe to share between coroutines. The bundle does not proxy it. |
| `swoole_bundle.unmanaged_factory` | A factory that creates stateful objects at runtime, outside the container. |
| `swoole_bundle.stability_checker` | A [stability checker](#check-pooled-instances-with-stability-checkers). Autoconfiguration adds it. |
| `swoole_bundle.disposer` | A [disposer](#limit-idle-instances-and-dispose-of-dropped-ones). Autoconfiguration adds it. |

### Decorated services

Tag a decorator `swoole_bundle.decorated_stateful_service` to proxy a service further down its decoration chain. The
bundle goes down the chain from the tagged decorator and proxies the first service that Symfony resets or that is
tagged `swoole_bundle.stateful_service`. This behaviour can change in later releases.

### Safe stateful services

Tag a service `swoole_bundle.safe_stateful_service` when it implements `ResetInterface` but is safe to share between
coroutines, so it does not need a proxy. The bundle's Doctrine integration tags the `doctrine` registry this way, and
its Monolog integration the `stream` and `rotating_file` handlers: a worker has one of each, and a queue writes its
lines one at a time. To get one per coroutine instead, list the handler in `stateful_services`.

### Factories that create objects at runtime

Some services create stateful objects themselves, at runtime, so the container never sees those objects. Tag the
factory `swoole_bundle.unmanaged_factory`. The bundle wraps the factory, and each object that the factory method
returns is a proxy with an instance per coroutine:

```yaml
services:
  App\Repository\RepositoryFactory:
    tags:
      - name: swoole_bundle.unmanaged_factory
        factoryMethod: newInstance
        returnType: App\Repository\InMemoryRepository
        limit: 15
        resetter: app.repository_resetter
```

The tag takes these attributes:

| Attribute | Required | What it sets |
| --- | --- | --- |
| `factoryMethod` | yes | The method that creates the objects. Add one tag for each factory method. |
| `returnType` | no | The class of the objects. The default is the declared return type of the method. A `%parameter%` works too. |
| `limit` | no | How many objects coroutines can use at once. The default is `max_service_instances`. |
| `resetter` | no | The id of a service that resets an object. |
| `initializer` | no | The id of a service that prepares an object each time the pool assigns it to a coroutine. |

A `readonly` factory works too. The bundle wraps it in an access interceptor that is `readonly` as well. The
interceptor keeps the factory and its interceptors in one mutable state object. You can still set interceptors on it
after the container builds it, as the ProxyManager interface allows. The objects that the factory returns get a
readonly proxy when their class is readonly.

## Reset pooled services

Symfony's own reset does not suit coroutines. Symfony's `services_resetter` resets every service that the container
has built, at the start of each request. With coroutines, that would make each request take an instance of every
stateful service from its pool, only to reset it. Requests would wait for instances they never use, because each pool
has a [limit](#limit-concurrency).

The bundle takes the pooled services out of Symfony's reset. Each pool resets an instance when the coroutine that used
it ends, before another coroutine can take it. A request that never calls a service never takes an instance of it. A
liveness probe that does not touch the database does not take a database connection. Expensive resources such as
connections are used only when a request needs them.

The bundle reads the reset methods from Symfony's `services_resetter`, so a service tagged `kernel.reset` or
implementing `ResetInterface` needs nothing more.

Since Symfony 8.2, a `kernel.reset` tag can say when its method runs, with the `on_shutdown` attribute:

- `on_shutdown: only` marks a method that runs only when the kernel shuts down. Examples are the event dispatcher's
  `shutdown()`, and `close()` of mailer and messenger transports, lock stores and session handlers. The bundle never runs
  it on a pooled instance between requests. A service whose `kernel.reset` tags all set `on_shutdown: only` is not
  pooled because of those tags.
- `on_shutdown: flag`, or no `on_shutdown` at all, marks a method that runs between requests.

### Write a custom resetter

Write a resetter when a service needs more than its reset method. A resetter implements
`SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Resetter`, which has one method, `reset(object $service): void`.

Register the resetter as a service, and name its id in the `resetter` attribute of the service's tag:

```yaml
services:
  my_custom_resetter:
    class: My\Custom\ResetterClass

  some_stateful_service:
    class: My\Stateful\ServiceClass
    tags: [{ name: swoole_bundle.stateful_service, resetter: my_custom_resetter }]

  some_safe_stateful_service:
    class: My\Stateful\SafeServiceClass
    tags: [{ name: swoole_bundle.safe_stateful_service, reset_on_each_request: true }]

  some_unmanaged_factory:
    class: My\Unmanaged\FactoryClass
    tags: [{ name: swoole_bundle.unmanaged_factory, factoryMethod: create, resetter: my_custom_resetter }]
```

### Reset services in a loop

A pool resets an instance when the coroutine that holds it ends. A loop that handles many units of work in one
coroutine, such as `messenger:consume` or a worker of your own, ends only when the process stops. Symfony's
`services_resetter` resets such a loop's services between the units of work:

- `messenger:consume` calls it after each message.
- In a worker of your own, inject `services_resetter` and call its `reset()` method after each unit of work.
  Otherwise debug services such as the stopwatch keep every event for as long as the process lives.

With coroutines, `services_resetter` resets these services:

- The pooled services, but only the instances that the calling coroutine holds. Instances of other coroutines stay as
  they are. This includes the entity managers, which it clears.
- A shared service without a pool, only if you set `reset_on_each_request: true` on its
  `swoole_bundle.safe_stateful_service` tag. Other coroutines can be using a shared service at that moment, so set it
  only on a service that can be reset at any time.

The kernel also calls `services_resetter` at the start of each request, when the request's coroutine holds no pooled
service yet.

### Prepare instances with an initializer

An initializer runs each time a pool assigns an instance to a coroutine, for a new instance and for a free one. The
bundle uses one to ping each Doctrine connection before a coroutine uses it. An initializer implements
`SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Initializer`, which has one method,
`initialize(object $service): void`. Name its service id in the `initializer` attribute of the service's tag.

## Check pooled instances with stability checkers

A stability checker decides whether an instance is still usable when its coroutine gives it back. When the checker
returns `false`, the pool drops the instance, and the next coroutine gets a new instance from the container. When it
returns `true`, the pool keeps the instance for the next coroutine.

A stability checker implements `SwooleBundle\SwooleBundle\Bridge\Symfony\Container\StabilityChecker`. With
autoconfiguration, the bundle tags it `swoole_bundle.stability_checker`, so you don't need to tag it yourself. The
checker applies to the pooled services whose class is exactly the class that `getSupportedClass()` returns.

The bundle's checker for entity managers is an example:

```php
<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Doctrine\ORM;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\StabilityChecker;
use UnexpectedValueException;

final class EntityManagerStabilityChecker implements StabilityChecker
{
    public function isStable(object $service): bool
    {
        if (!$service instanceof EntityManagerInterface) {
            throw new UnexpectedValueException(
                sprintf('Invalid service - expected %s, got %s', EntityManagerInterface::class, $service::class)
            );
        }

        return $service->isOpen();
    }

    public static function getSupportedClass(): string
    {
        return EntityManager::class;
    }
}
```

The bundle has checkers for these services:

- **Doctrine entity managers:** an entity manager that an exception closed is dropped.
- **Doctrine DBAL connections:** a connection still inside a transaction is dropped. A request that ends with an open
  transaction has failed, and the connection can be broken. A deadlock in a nested transaction is the typical case.
- **The event dispatchers that the bundle pools:** the application's dispatcher and the dispatcher of every firewall,
  with or without the debug dispatcher around them.

The event dispatcher needs a checker for this reason. A dispatcher sorts the listeners of an event the first time it
dispatches the event, and builds each lazy listener on the way. When building a listener throws, the dispatcher keeps
the listeners sorted so far as the complete list and never sorts that event again. On Symfony 8.2 that list is empty.
A pooled debug dispatcher that failed this way once would leave out every `kernel.request` listener, the router
included, for every later request that it served. The checker drops such a dispatcher when its request ends.

## Limit idle instances and dispose of dropped ones

By default, a pool keeps every instance that coroutines give back. After a burst of concurrent requests, the pool
keeps as many instances as were in use at once, for as long as the worker runs. For most services that costs only
memory. A database connection also holds a session on the database server, which keeps it open until its own idle
timeout ends it. For MySQL, `wait_timeout` is 8 hours by default. A few workers after a few bursts can hold more
sessions than the database allows.

To limit how many free instances each pool keeps, set `swoole.platform.coroutines.max_idle_service_instances`. To set
the limit for one service, use the `idle_limit` attribute of its tag:

```yaml
swoole:
  platform:
    coroutines:
      max_idle_service_instances: 4

services:
  some_stateful_service:
    class: My\Stateful\ServiceClass
    tags: [{ name: swoole_bundle.stateful_service, limit: 20, idle_limit: 2 }]
```

`limit` is how many instances can be in use at once. `idle_limit` is how many of them the pool keeps after
coroutines give them back. `0` keeps none.

A pool drops an instance in three cases:

- The coroutine gives the instance back, and the pool already keeps `idle_limit` free instances.
- The stability checker of the instance rejects it.
- The worker exits, and the pool drains its free instances.

The pool hands each dropped instance to the disposer of its class, which releases what the instance holds. A
disposer implements `SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Disposer`. With autoconfiguration, the bundle
tags it `swoole_bundle.disposer`, as it does for stability checkers. The bundle's `ConnectionDisposer` closes a DBAL
connection, so its database session ends when the pool drops it. An instance of a class without a disposer is
released when PHP collects it.

A coroutine gives its instances back as it ends, but before it has fully ended. When another coroutine takes a free
instance, the pool prefers one whose coroutine has ended. If all the free instances belong to coroutines that are
still ending, the coroutine waits until one of them is gone. Two running coroutines never use one instance.

## Limit concurrency

Set `swoole.platform.coroutines.max_concurrency` to limit how many requests each HTTP worker runs at once. The other
requests wait for a turn, in the order they came:

```yaml
swoole:
  platform:
    coroutines:
      enabled: true
      max_concurrency: 100
      max_queued_requests: 200
      max_service_instances: 50
```

- `max_queued_requests` limits how many requests wait for a turn. The worker answers any request over that limit with
  `503 Service Unavailable` and `Retry-After: 1` at once. The default is the value of `max_concurrency`. Raise it to
  absorb longer bursts. Each waiting request holds its memory, about 90 KiB on Swoole and 145 KiB on OpenSwoole before
  the application touches it.
- `max_service_instances` limits how many instances of one service coroutines can use at once. The default is
  `max_concurrency`, or `max_coroutines` (100000 by default) when `max_concurrency` is not set. Set it lower than
  `max_concurrency` to use fewer instances than requests. A coroutine that needs an instance over the limit waits
  until another coroutine gives one back.
- `max_coroutines` sets the extension's `max_coroutine` setting, the number of coroutines a process can run.

In HTTP workers, the bundle's request handler enforces `max_concurrency` on both extensions, and the bundle lifts
OpenSwoole's own coroutine limit there. In task workers, `max_concurrency` stays OpenSwoole's own limit on how many
tasks run at once. Swoole has no such limit.

To limit the connections of each Doctrine connection separately, see
[Limit Doctrine connections](swoole-doctrine.md#limit-the-connections-of-each-worker).

## Start your own coroutines with `CoWrapper::go()`

If your code starts coroutines itself, start them with
`SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper::go()` instead of `go()` or `Co::go()`. A coroutine that
`CoWrapper::go()` starts resets and gives back its pooled instances when it ends. A coroutine that `go()` starts keeps
them, and the pools run out of instances.

```php
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;

CoWrapper::go(static function () use ($repository): void {
    $repository->refreshCache();
});
```

## Check the result

List the services that the bundle has proxied:

```bash
bin/console swoole:debug:service-pools
bin/console swoole:debug:service-pools --filter=twig
```

The command reads the container that the application runs, so it also works in production. Use `debug:container` to
look at one pooled service:

```bash
# the proxy, the original service and its pool
bin/console debug:container twig
bin/console debug:container twig.swoole_coop.wrapped
bin/console debug:container twig.swoole_coop.service_pool
```

[Console commands](console-commands.md#swooledebugservice-pools) explains the output of both commands.

If a service that keeps request data is missing from the list, [mark it](#mark-your-stateful-services).
