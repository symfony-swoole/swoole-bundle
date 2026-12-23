# Use Doctrine with the bundle

A worker keeps its Doctrine connections and entity managers in memory for many requests. This guide shows what the
bundle and DoctrineBundle do about that, and when to add the
[resetter bundle](https://github.com/symfony-swoole/resetter-bundle), the package `swoole-bundle/resetter-bundle`.

In short:

- Without coroutines, the resetter bundle is optional. Use it in production.
- With coroutines, the resetter bundle is required.

## What the bundle and DoctrineBundle do

### Without coroutines

The bundle does nothing Doctrine-specific when coroutines are off. DoctrineBundle's `doctrine` registry is tagged
`kernel.reset`, so Symfony resets it between requests. The reset clears every open entity manager and replaces an
entity manager that an exception closed.

Nothing looks after the connections. The database server closes a connection that stays idle longer than its timeout,
such as MySQL's `wait_timeout`. A worker that gets no requests for that long keeps the closed connection, and the
first query of its next request fails. The resetter bundle prevents that failure.

### With coroutines

With coroutines on, the bundle's [`DoctrineProcessor`](../src/Bridge/Doctrine/DoctrineProcessor.php) prepares
Doctrine for concurrent requests:

- Each coroutine gets its own DBAL connection and its own entity manager from a service pool. The event manager of
  each connection is pooled too.
- The repositories that an entity manager creates use the entity manager of the calling coroutine.
- The `doctrine` registry finds the entity manager of a class through the entity managers' mapping drivers, so a
  request that does not use Doctrine takes no entity manager from the pool. Symfony's `EntityValueResolver` asks the
  registry about each service argument of a controller.
- When a coroutine ends, the pool clears its entity manager before another coroutine can take it.
- The pool drops an entity manager that an exception closed, and a connection that is still inside a transaction. The
  next coroutine gets a new one.
- The pool closes each connection that it drops, so the database session ends at once.
- Each time the pool hands a connection to a coroutine, the bundle pings the connection through the resetter bundle.
  A connection that the database server closed is opened again.
- On ORM versions before 3.4, or with native lazy objects turned off, the bundle generates Doctrine's proxy classes
  under a lock. Two coroutines never generate the same class at once.
- With the profiler on, the bundle empties Doctrine's query log after each request. Without that, the log grows until
  the worker reaches `memory_limit`.

> [!IMPORTANT]
> The bundle's Doctrine integration builds on the resetter bundle. With coroutines on, if DoctrineBundle is installed
> and the resetter bundle is not, the container does not compile, and the error names the package to install.

## What the resetter bundle adds

The resetter bundle looks after connections in a long-running process:

- It pings each DBAL connection at the start of each request, and reconnects a connection that the database server
  closed. Set `ping_interval` to ping a connection at most once in that many seconds.
- With `check_active_transactions`, it rolls back a transaction that the previous request left open.
- With `failover_connections`, it reconnects reader and writer connections after a database failover. It supports
  only AWS Aurora.
- It pings the Redis Cluster connections that you list in `redis_cluster_connections`, and reconnects them after a
  failover.
- It lets you exclude entity managers and connections from all of this.

The bundle uses the resetter bundle in two more places:

- With coroutines, the bundle does not ping every connection at the start of a request. It pings each pooled
  connection when a coroutine takes it, with the resetter bundle's alive keeper. If you set `ping_interval`, the bundle
  replaces the resetter bundle's interval keeper with one that tracks the interval of each connection separately.
- Without coroutines, the resetter bundle also pings the PDO connection of the bundle's
  [session handler](swoole-session.md). Without the resetter bundle, nothing pings that connection.

## Install the resetter bundle

1. Require the package:

   ```shell
   composer require swoole-bundle/resetter-bundle
   ```

2. Register the bundle in `config/bundles.php`, unless Symfony Flex has done it:

   ```php
   return [
       // ...
       SwooleBundle\ResetterBundle\SwooleBundleResetterBundle::class => ['all' => true],
       // ...
   ];
   ```

The resetter bundle works without configuration. Its options are under the `swoole_bundle_resetter` key, and the
[resetter bundle's README](https://github.com/symfony-swoole/resetter-bundle) describes them.

## Use Doctrine with coroutines

[Install the resetter bundle](#install-the-resetter-bundle), then [turn on coroutines](coroutines-setup.md). Doctrine
needs no further configuration.

### Limit the connections of each worker

By default, each worker can open as many instances of each Doctrine connection as
`swoole.platform.coroutines.max_service_instances` allows, one for each coroutine that uses it. The database server
limits the connections of all workers together. Set a lower limit for each worker under
`swoole.platform.coroutines.doctrine_processor_config`:

```yaml
swoole:
  platform:
    coroutines:
      enabled: true
      doctrine_processor_config:
        # at most 10 instances of each connection in each worker
        global_limit: 10
        limits:
          # at most 9 instances of the connection named "default" in each worker
          default: 9
```

- `global_limit` applies to every connection that `limits` does not name. It accepts values from 1 to 200.
- `limits` sets the limit of one connection, by the connection's name in the DoctrineBundle configuration.

An entity manager gets the limit of its connection. When all the instances of a connection are in use, the next
coroutine that needs one waits until another coroutine gives one back.

A pool keeps the connections that coroutines give back, and each one keeps a session open on the database server. To
close the extra connections after a burst of requests, set `swoole.platform.coroutines.max_idle_service_instances`.
[Limit idle instances](coroutines-setup.md#limit-idle-instances-and-dispose-of-dropped-ones) describes it.

### A registry class of your own

With coroutines, the bundle replaces the class of DoctrineBundle's `doctrine` registry with
[`CoroutinesRegistry`](../src/Bridge/Doctrine/CoroutinesRegistry.php). If your application gives the registry a
class of its own, extend `CoroutinesRegistry` instead of DoctrineBundle's `Registry`. Otherwise the bundle leaves your
class in place, and every request whose controller has a service argument holds an entity manager from the pool until
the request ends. The pool's limit then caps the concurrency of the whole application.

### Messenger consumers

A `messenger:consume` loop handles many messages in one coroutine. The bundle runs the pool's resetters and stability
checks before each message, and drops broken instances as soon as a message fails. A message that closed the entity
manager or left a transaction open does not break the messages after it.

With `--concurrency`, one consumer handles many messages at once, each in a coroutine and with a connection of its own.
[Handle many messages at once in one consumer](swoole-task-worker-commands.md#handle-many-messages-at-once-in-one-consumer)
describes the limits it needs.
