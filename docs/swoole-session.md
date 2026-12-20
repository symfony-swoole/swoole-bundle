# Store sessions in shared memory

The bundle can keep Symfony sessions in a table in shared memory. The master process creates the table before it
creates the workers, so every worker reads and writes the same sessions, with no other process in between. The
table is a `Swoole\Table`, which both Swoole and OpenSwoole provide.

The sessions live as long as the server. When the server stops, they are gone. To keep sessions across restarts,
or to share them with other servers, [store them through a session handler](#store-sessions-through-a-session-handler)
instead.

## Turn on the session table

1. Size the table in `config/packages/swoole.yaml`:

    ```yaml
    swoole:
        session:
            max_data_bytes: 4096
            max_active_sessions: 1024
    ```

    | Option | Default | Description |
    | --- | --- | --- |
    | `swoole.session.max_data_bytes` | `4096` | The largest serialized session that one row holds, in bytes. |
    | `swoole.session.max_active_sessions` | `1024` | The number of rows in the table. The extension rounds it up to the next power of 2. |

2. Point Symfony's session at the bundle in `config/packages/framework.yaml`:

    ```yaml
    framework:
        session:
            storage_factory_id: swoole_bundle.session.table_storage_factory
            cookie_lifetime: 3600
    ```

    > [!IMPORTANT]
    > Set `framework.session.cookie_lifetime` to a positive number of seconds. It is also how long a session lives
    > in the table. Without it, the bundle reads PHP's `session.cookie_lifetime`, which is 0 by default, and saving
    > a session fails with `Provided TTL "0" is not a positive number.`

The session cookie is named `SWOOLESSID`. With `framework.session.cookie_secure: auto`, the Symfony default, the
bundle marks the cookie `Secure` on every request that came over HTTPS.

## Size the table

The table has a fixed size, which the master process sets when the server starts. It cannot grow. Plan for these
limits:

- **Rows.** When the table cannot store a new session, saving it fails with `Could not store session "...": the
  session table is full.` The table can refuse a row before it holds `max_active_sessions` rows, because hash
  conflicts take rows from a separate, smaller pool. A table of 64 rows has refused its 47th key. Leave headroom.
- **Size of a session.** The bundle stores a session with `serialize()`. If the result is longer than
  `max_data_bytes`, saving the session fails with `Storage data must not exceed ... bytes`.
- **Session ID.** A key in the table holds at most 63 bytes. The bundle generates IDs of 63 hexadecimal
  characters, and replaces any other ID that a client sends with a new one.

## Remove expired sessions

A session expires `cookie_lifetime` seconds after the last request that used it. A request that reads an expired
session deletes it, and gets a new session with a new ID.

Expired sessions stay in the table until garbage collection removes them. The bundle runs garbage collection on a
share of the requests that save a session, as PHP does:

```
random_int(1, gc_divisor) <= gc_probability
```

The bundle reads `framework.session.gc_probability` and `framework.session.gc_divisor`. If you don't set them,
it reads PHP's `session.gc_probability` and `session.gc_divisor`. With PHP's defaults of 1 and 100, garbage
collection runs on 1% of the saves. Set `gc_probability` to 0 to turn garbage collection off. Expired sessions
then keep their rows until a request reads them again.

## Know how concurrent requests of one session behave

Nothing locks a session between the read and the write of a request. If two requests of one session overlap, the
one that finishes last wins.

To keep that from losing data, the bundle writes a session back only when the request changed it. A request that
changed nothing only moves the expiry of the session, as PHP's `lazy_write` does. So a request that only reads
the session does not overwrite a CSRF token that another request stored in the meantime.

## Store sessions through a session handler

To keep sessions in a database, the bundle can store them through any `\SessionHandlerInterface`, for example
Symfony's `PdoSessionHandler`. Set both options in `config/packages/framework.yaml`:

```yaml
framework:
    session:
        storage_factory_id: swoole_bundle.session.table_storage_factory
        handler_id: App\Session\PdoSessionHandler
        cookie_lifetime: 3600
```

The bundle then replaces the table with `SessionHandlerInterfaceStorage`, an adapter that calls the handler. Set
`handler_id` explicitly, to the ID of a service: the bundle reads it from your configuration, not from Symfony's
default. With coroutines on, the bundle also tags the handler as a stateful service, so that each coroutine gets
an instance of its own.

A handler works with these limits:

- **The handler controls expiry.** `SessionHandlerInterface::write()` takes no lifetime, so the bundle cannot pass
  one. Set the lifetime in the handler, for example with the `ttl` option of `PdoSessionHandler`, or with PHP's
  `session.gc_maxlifetime`.
- **Only some handlers report an expired session.** If the handler has an `isSessionExpired()` method, as
  `PdoSessionHandler` has, a request that reads an expired session gets a new ID. With other handlers, it does not.
- **`count()` throws a `LogicException`.** A handler cannot count its sessions.
- **A lock lasts for one call, not for a request.** The adapter opens and closes the handler around each read,
  write and delete. A lock that the handler takes, for example with `PdoSessionHandler::LOCK_TRANSACTIONAL`, is
  released between those calls, so it does not protect a read followed by a write.

### Keep the PDO connection of the handler alive

A worker keeps the PDO connection of the session handler for as long as the worker lives. A database does not keep
an idle connection that long. MySQL closes it after its `wait_timeout`, which is eight hours by default, and a
restart of the database closes all of them. The next request of the worker then fails with
`SQLSTATE[HY000]: General error: 2006 MySQL server has gone away`, and so does every request after it.

To have the bundle look after the connection, create it with `PdoConnectionFactory`:

```php
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\Session\PdoSession\PdoConnectionFactory;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

$services->set('app.session.pdo', PDO::class)
    ->factory([PdoConnectionFactory::class, 'newInstanceFromDsnOrUrl'])
    ->arg('$dsnOrUrl', env('DATABASE_URL')->resolve())
    ->tag('swoole_bundle.stateful_service'); // with coroutines: one connection for each coroutine

$services->set(PdoSessionHandler::class)
    ->arg('$pdoOrDsn', service('app.session.pdo'));
```

The bundle gives each such service an alive keeper, `PingingPDOAliveKeeper`, with the service ID
`swoole_bundle.session.pdo.alive_keeper.<service id>`. The keeper sends `SELECT 1`. If no answer comes, it
constructs the connection again in place, with the arguments it was constructed with. PDO cannot reconnect, and
the handler must keep the same object. The keeper never does this inside a transaction, and it logs the reconnect
at `info` level.

When the keeper runs depends on how the server runs:

- **With coroutines,** before a coroutine uses a connection from the pool. The bundle sets `PDOKeepAliveInitializer`
  as the `initializer` of the `swoole_bundle.stateful_service` tag of the service, as it does for Doctrine
  connections. If the tag already names an initializer, the bundle leaves it as it is.
- **Without coroutines,** as a request starts, through
  [swoole-bundle/resetter-bundle](https://github.com/symfony-swoole/resetter-bundle). The bundle adds a
  `ConnectionsHandler` of the resetter bundle, with `PDOPlatformAliveKeeper`, to the initializers of its request
  cycle, next to the one for Doctrine. It checks only a connection that is already open, so a request that uses no
  session opens no connection. Without the resetter bundle, nothing looks after the connection, as nothing looks
  after Doctrine connections.

To look after a connection in another way, implement `PDOAliveKeeper` and decorate the alive keeper service. A
connection that you construct yourself with `new PDO(...)` is yours to look after.

## How the bundle creates the table before the fork

The table must exist before the master process creates the workers. Otherwise each worker would create a table of
its own, and the workers would not share sessions. Two classes make sure of that:

1. `SwooleTableStorageConfiguratorPass` reads `framework.session.storage_factory_id`. When it is
   `swoole_bundle.session.table_storage_factory`, the pass tags `WithSwooleTableStorageConfigurator` as a server
   configurator.
2. `WithSwooleTableStorageConfigurator` does nothing itself. It holds `SwooleTableStorage`, so the container
   creates the storage, and with it the table, in the master process before the server starts.

The other classes of the feature are these:

| Class | Role |
| --- | --- |
| [`SwooleTableStorage`](../src/Server/Session/SwooleTableStorage.php) | Wraps the `Swoole\Table`. Gets, sets, touches and deletes sessions, and collects garbage. |
| [`SwooleSessionStorage`](../src/Bridge/Symfony/HttpFoundation/Session/SwooleSessionStorage.php) | Implements Symfony's `SessionStorageInterface`. Writes a session only when it changed, and runs garbage collection on `save()`. |
| [`SwooleSessionStorageFactory`](../src/Bridge/Symfony/HttpFoundation/Session/SwooleSessionStorageFactory.php) | Creates a `SwooleSessionStorage` for each request, with the lifetime and the garbage collection settings. |
| [`SessionHandlerInterfaceStorage`](../src/Bridge/Symfony/HttpFoundation/Session/SessionHandlerInterfaceStorage.php) | Stores sessions through a `\SessionHandlerInterface` when `handler_id` is set. |
