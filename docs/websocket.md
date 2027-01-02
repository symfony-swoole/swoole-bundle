# WebSocket server

The server can take WebSocket connections on a port of its own and hand them to services of your application: a
handler for each path. The handshake is a request to your Symfony kernel, so your firewalls and access rules decide
who connects, and the authenticated user stays with the connection.

The HTTP server isn't changed by it. The main port serves HTTP as before, and a request that asks it for an upgrade
gets no upgrade.

- [Turn on the WebSocket port](#turn-on-the-websocket-port)
- [Write a handler](#write-a-handler)
- [The handshake goes through the kernel](#the-handshake-goes-through-the-kernel)
- [What runs where](#what-runs-where)
- [Back-pressure](#back-pressure)
- [Reach connections from anywhere](#reach-connections-from-anywhere)
- [Running mode: use `process`](#running-mode-use-process)
- [Pings, idle connections and reloads](#pings-idle-connections-and-reloads)
- [Metrics and access log](#metrics-and-access-log)
- [What each extension supports](#what-each-extension-supports)

## Turn on the WebSocket port

```yaml
# config/packages/swoole.yaml
swoole:
    http_server:
        websocket:
            enabled: true
            port: 9502
```

`swoole:server:run` and `swoole:server:start` then print a third address:

```console
 [OK] Swoole HTTP Server started on http://0.0.0.0:9501
 [OK] WebSocket Server started on ws://0.0.0.0:9502
```

The [configuration reference](configuration-reference.md#websocket-server) lists every option. The port has no
command-line option; to set it per run, use an environment variable in the configuration, such as
`port: '%env(int:WEBSOCKET_PORT)%'`.

The port speaks `ws://`. For `wss://`, put a proxy that terminates TLS in front of it, and forward the `Upgrade` and
`Connection` headers.

## Write a handler

A handler is a service that implements
[`WebSocketHandler`](../src/WebSocket/WebSocketHandler.php), registered for a path with the `#[AsWebSocketHandler]`
attribute:

```php
namespace App\Live;

use SwooleBundle\SwooleBundle\WebSocket\AsWebSocketHandler;
use SwooleBundle\SwooleBundle\WebSocket\CloseReason;
use SwooleBundle\SwooleBundle\WebSocket\Connection;
use SwooleBundle\SwooleBundle\WebSocket\Frame;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketHandler;

#[AsWebSocketHandler(path: '/live')]
final class LiveHandler implements WebSocketHandler
{
    public function onOpen(Connection $connection): void
    {
        $connection->attributes()->set('messages', 0);
        $connection->push('welcome');
    }

    public function onMessage(Connection $connection, Frame $frame): void
    {
        $count = $connection->attributes()->getInt('messages') + 1;
        $connection->attributes()->set('messages', $count);

        $connection->push(sprintf('%d: %s', $count, $frame->data()), $frame->isBinary());
    }

    public function onClose(Connection $connection, CloseReason $reason): void
    {
        // $reason->code() is 1000, 1001, 1006, 1012, ... and $reason->byPeer() says who ended it
    }
}
```

The attribute needs autoconfiguration, which Symfony's default `services.yaml` turns on. Without it, name the
handler in the configuration instead:

```yaml
swoole:
    http_server:
        websocket:
            enabled: true
            handlers:
                /live: App\Live\LiveHandler
                /feed:
                    service: App\Live\FeedHandler
                    concurrent: true
```

A path is matched as it is: `/live` takes `ws://host:9502/live` and `ws://host:9502/live?room=1`, and nothing else.
It can't have a placeholder. A path has one handler.

What a handler works with:

- **[`Frame`](../src/WebSocket/Frame.php)** is a whole message: `data()`, `isText()`, `isBinary()`. The extension
  joins a fragmented message before the handler sees it.
- **[`Connection`](../src/WebSocket/Connection.php)** is the open connection:

  | Method | What it gives |
  | --- | --- |
  | `id()` | The extension's id of the connection, unique among the server's open connections. |
  | `path()` | The path it was opened on. |
  | `push(string $data, bool $binary = false): bool` | Sends a message. Answers `false` when the connection is gone or its send buffer is full. It doesn't wait and doesn't throw. |
  | `close(int $code = 1000, string $reason = '')` | Sends a close frame and ends the connection. `onClose()` follows. |
  | `isOpen()`, `isWritable()` | Whether it's open, and whether a push would be taken now. |
  | `request()` | The Symfony `Request` of the handshake: its query, headers, cookies and attributes. |
  | `token()`, `user()` | The security token the handshake was authenticated with and its user, or `null`. |
  | `subprotocol()` | The subprotocol picked at the handshake, or `null`. |
  | `attributes()` | A `ParameterBag` of the connection's own, gone with it. |

- **[`CloseReason`](../src/WebSocket/CloseReason.php)** says why a connection ended: `code()`, `reason()` and
  `byPeer()`. A client that vanished without a close frame is 1006.

> [!IMPORTANT]
> A handler is one service for every connection of its worker. Keep what belongs to a connection in
> `$connection->attributes()`, not in properties of the handler.

An exception that a handler throws is logged to the `swoole` channel, and its connection is closed with code 1011.

## The handshake goes through the kernel

An upgrade request on the WebSocket port is handled as a request. The bundle turns it into a Symfony `Request` and
sends it through the kernel, with your listeners, firewalls and access rules:

```mermaid
sequenceDiagram
    participant C as Client
    participant P as WebSocket port
    participant K as Symfony kernel
    participant H as Your handler
    C->>P: GET /live, Upgrade: websocket
    P->>K: handle(Request)
    Note over K: firewall, access rules, listeners
    K-->>P: WebSocketUpgrade (101), or 401, 403, ...
    P-->>C: the kernel's answer
    P->>H: onOpen(), if it was the upgrade
```

- **The bundle adds the route.** For each path with a handler, the bundle adds a route to a controller of its own,
  which answers [`WebSocketUpgrade`](../src/WebSocket/WebSocketUpgrade.php): a `Response` with status 101. You declare
  nothing but the handler. `bin/console debug:router` lists the routes as `swoole_bundle_websocket_*`. They come
  before your own routes.
- **Authorization is Symfony's.** A firewall that covers the path authenticates the request: a session cookie, an
  API key, a bearer token. An `access_control` rule on the path applies.

  ```yaml
  # config/packages/security.yaml
  security:
      firewalls:
          live:
              pattern: ^/live
              stateless: true
              access_token:
                  token_handler: App\Security\AccessTokenHandler
      access_control:
          - { path: ^/live, roles: ROLE_USER }
  ```

- **Any other answer of the kernel is sent as it is**, and no connection opens: a 401 from the firewall's entry point,
  a 403 from an access rule, a redirect.
- **The token stays with the connection.** `Connection::user()` gives the user that the handshake was authenticated
  as. The bundle doesn't look at the token again. A handler that has to notice the end of an account or of a session
  closes the connection itself.
- **Only on the WebSocket port.** The bundle answers two requests on that port without the kernel: 426 for a
  request that asks for no upgrade, and 404 for an upgrade request on a path with no handler. On the main port, a
  handler's path is an ordinary request to a route that answers 426.

> [!WARNING]
> Browsers send a site's cookies with a WebSocket handshake from any other site, and the same-origin policy doesn't
> apply to WebSocket. If your handshake is authenticated by a cookie, check the `Origin` header of the request, in a
> listener on `kernel.request` or in your authenticator, and refuse the origins you don't serve.

The [`kernel.terminate`](https://symfony.com/doc/current/reference/events.html#kernel-terminate) listeners of the
handshake run before `onOpen()`.

## What runs where

- **A connection belongs to one worker.** Its handshake, every one of its frames and its close reach the same
  worker, which keeps its `Connection` object.
- **Each callback runs in a coroutine of its own**, as a request does. With
  [coroutines turned on](coroutines-setup.md), the pooled and stateful services that a callback used go back to their
  pools when it returns, so a handler can use Doctrine or anything else a controller can. Start a coroutine of your
  own with `CoWrapper::go()`, as in a controller.
- **A frame is not a request.** No kernel events are dispatched for a frame, and no services are reset between
  frames as they are between requests without coroutines. A handler that keeps state in a service keeps it until
  the next request of its worker.
- **The messages of one connection are handled in order.** The next message of a connection waits until the handler
  has returned from the one before. `onOpen()` comes first, and `onClose()` comes after the callback that was
  running. Other connections aren't held up. At most `max_pending_messages` messages of a connection wait; one more
  closes it with code 1013.
- **`concurrent: true` lifts the order.** Set it in the attribute or in the configuration, and the messages of one
  connection run side by side.

The bundle refuses the `round_robin` and `preemptive` values of `swoole.http_server.settings.dispatch_mode` together
with the WebSocket port, because they hand the frames of one connection to different workers.

## Back-pressure

A handler that sends more than its client reads fills the connection's send buffer.

- `push()` answers `false` once the buffer holds `buffer_high_watermark` bytes. The message isn't sent and isn't
  queued. The handler drops it, closes the connection, or waits.
- To know when to go on, implement
  [`WritableAwareHandler`](../src/WebSocket/WritableAwareHandler.php):

  ```php
  use SwooleBundle\SwooleBundle\WebSocket\WritableAwareHandler;

  final class FeedHandler implements WritableAwareHandler
  {
      // onOpen(), onMessage(), onClose()

      public function onWritable(Connection $connection): void
      {
          // the buffer drained to buffer_low_watermark: send what was held back
      }
  }
  ```

  `onWritable()` is called once each time the buffer went from full to drained, on the connection's own worker.
- `Connection::isWritable()` says whether a push would be taken now.

The bundle learns that a buffer is full from the extension's buffer events, which arrive through the worker's event
loop. A handler that pushes megabytes in one loop without waiting for anything gets `true` for all of them, and
`false` only from the next callback on. Push in pieces, and check the answer.

## Reach connections from anywhere

`Connection::push()` works on the connection's own worker. To send to a connection from another worker, from a
controller or from a task, or to go over the connections of a path, inject
[`WebSocketConnections`](../src/WebSocket/WebSocketConnections.php):

```php
use SwooleBundle\SwooleBundle\WebSocket\WebSocketConnections;

final class Announcer
{
    public function __construct(private WebSocketConnections $connections) {}

    public function announce(string $message): void
    {
        foreach ($this->connections->each('/live') as $id) {
            $this->connections->push($id, $message);
        }
    }
}
```

| Method | What it does |
| --- | --- |
| `push(int $id, string $data, bool $binary = false): bool` | Sends to the connection with that id, whichever worker it belongs to. `false` when there's no such WebSocket connection or its buffer is full. |
| `close(int $id, int $code = 1000, string $reason = ''): bool` | Closes it. The handler's `onClose()` runs on the connection's own worker, with that code. |
| `has(int $id): bool` | Whether that id is an open WebSocket connection. |
| `each(string $path): iterable` | The ids of the open connections of a path. |
| `count(?string $path = null): int` | How many are open, on a path or on all. |

The ids are the server's, so they mean something on this server only. The bundle has no rooms, topics or presence,
and no bus between servers: build those on `WebSocketConnections`, with the ids in your own store.

## Running mode: use `process`

Use `swoole.http_server.running_mode: process`, the default, for a server with a WebSocket port.

- **In `process` mode** the master process holds every connection and hands the workers their data. Any worker can
  push to any connection, because the master writes it. A worker that is reloaded doesn't take the port down with
  it: the bundle closes the worker's own connections with code 1012, and new connections are accepted the whole
  time.
- **In `reactor` mode** each worker accepts and holds its own connections. A connection is in one worker and ends
  with it.

What the bundle's tests show in `reactor` mode, on OpenSwoole 26.11 and Swoole 6.3:

| | `process` | `reactor` |
| --- | --- | --- |
| `Connection::push()`, on the connection's worker | Works | Works |
| `WebSocketConnections::each()` and `count()` | The whole server's connections | The whole server's connections: the list is in memory that the workers share |
| `WebSocketConnections::push()` and `close()` to a connection of another worker | Arrive | Arrive: both extensions pass the data on to the worker that holds the connection |
| A reload or a worker's stop | Each connection of the worker gets a close frame with 1012 and its `onClose()` | Swoole: the same. OpenSwoole: the extension drops the connections of some workers before it tells the worker that it is going. Those clients see the connection end without a close frame, and their handlers get `onClose()` with 1006 |
| A worker that crashes | Its connections stay open at the master. The worker that replaces it closes them with 1012. Their `onClose()` isn't called: the worker that knew them is gone | Its connections end with it. `onClose()` isn't called |

Nothing is refused at start in `reactor` mode.

## Pings, idle connections and reloads

- **Pings.** Every `ping_interval` seconds the server sends each connection a ping. Neither extension sends pings on
  its own, so a timer in each worker does. A client's ping is answered with a pong.
- **Idle connections.** A connection that sent nothing for `idle_timeout` seconds is closed with code 1001. Any frame
  counts, and so does the pong that a client sends back for the server's ping: browsers and most client libraries
  send it without being asked. Keep `idle_timeout` above `ping_interval`.
- **Reloads.** `swoole:server:reload`, a worker's stop and `worker_max_request` end a worker. The worker closes its
  connections with code 1012, which means "service restart", and calls their `onClose()` once each. Clients should
  connect again. [Hot module reload](hot-module-reload.md) reloads the workers too, on every change it can apply:
  in development, expect a 1012 whenever you save a file.
- **Message size.** A message over `max_frame_size` closes the connection with code 1009. Both extensions cut off
  a connection that sends more than their own limit, with no close frame. The bundle sets that limit to twice
  `max_frame_size`, which leaves it room to answer 1009 itself for anything up to there.

## Metrics and access log

With the [API server](configuration-reference.md#api-server) turned on, `GET /api/server/metrics` has a `websocket`
entry:

```json
{
    "websocket": {
        "connections_open": 12,
        "connections_opened": 340,
        "connections_closed": 328,
        "connections_closed_by_code": {"1000": 300, "1001": 20, "1006": 8},
        "handshakes_refused": 5,
        "frames_in": 10234,
        "frames_out": 20512,
        "bytes_in": 812345,
        "bytes_out": 4123456,
        "pushes_refused": 2
    }
}
```

With `Accept: application/openmetrics-text`, the same numbers are the `swoole_websocket_*` metrics.
`handshakes_refused` counts every request on the port that opened no connection. The byte counts are payload bytes.

With the [access log](swoole-access-logs.md) turned on, a handshake has the line of its request, with status 101. A
connection that closes has a line of its own on the same channel, with the client's address, the path, the close
code, the close reason and the seconds it was open:

```text
127.0.0.1 - "WEBSOCKET CLOSE /live" 1000 "" 42.381
```

## What each extension supports

The bundle adds nothing to the protocol that the extensions speak. It keeps the server object the extension's HTTP
server, adds a listener for the WebSocket port, and sends frames to it that the extension packs.

| | OpenSwoole 26.11 | Swoole 6.3 |
| --- | --- | --- |
| Text and binary messages, fragmented messages joined | Yes | Yes |
| Handshake through a callback, so through the kernel | Yes | Yes |
| Subprotocol, picked by the bundle | Yes | Yes |
| Buffer events with high and low watermarks | Yes | Yes |
| Pings sent by the extension | No: the bundle's timer | No: the bundle's timer |
| Close frame for an oversized message | No: the bundle sends 1009 up to twice the limit | No: the bundle sends 1009 up to twice the limit |
| Push to a connection of another worker in `reactor` mode | Yes | Yes |
| Close with 1012 on a reload in `reactor` mode | Not for every worker | Yes |
| Compression (`permessage-deflate`) | Not offered | Not offered |
| WebSocket over HTTP/2 (RFC 8441) | No | No |
| `wss://` on the WebSocket port itself | Not offered: use a proxy | Not offered: use a proxy |

Compression isn't offered, because a handshake through a callback skips the extension's own negotiation of it, and
the packing that the bundle sends frames with doesn't compress: OpenSwoole marks such a frame as compressed and
sends it as it is, and Swoole needs a build with zlib.

The bundle has no WebSocket client. Swoole's and OpenSwoole's `Coroutine\Http\Client::upgrade()` is one.
