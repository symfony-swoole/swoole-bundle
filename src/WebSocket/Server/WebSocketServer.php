<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Closure;
use Co;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;
use Swoole\WebSocket\CloseFrame;
use Swoole\WebSocket\Frame as SwooleFrame;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Common\Adapter\WebSocketFrames;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use SwooleBundle\SwooleBundle\WebSocket\CloseReason;
use SwooleBundle\SwooleBundle\WebSocket\Frame;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketHandler;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketUpgrade;
use SwooleBundle\SwooleBundle\WebSocket\WritableAwareHandler;
use Throwable;

/**
 * What the WebSocket port does in a worker: the handshake through the kernel, the worker's connections, and the
 * handlers' callbacks.
 *
 * The events of one connection all reach the same worker, which keeps the connection's object: the handshake's
 * request, every frame, the buffer events and the close. Each handler callback runs in a coroutine of its own where
 * the server runs its callbacks in coroutines, with the coroutine's pooled services given back when it ends, as
 * after a request. Without coroutines a callback runs where its event arrived, one at a time.
 *
 * @internal
 */
final class WebSocketServer implements ConnectionSink
{
    /**
     * The engine's websocket_status of a connection whose handshake is done.
     */
    private const int ENGINE_STATUS_ACTIVE = 3;

    /**
     * @var array<int, ServerConnection>
     */
    private array $connections = [];

    /**
     * The connections whose handshake request is still running: their onOpen() comes when it is done.
     *
     * @var array<int, ServerConnection>
     */
    private array $opening = [];

    private ?int $heartbeatTimer = null;

    private bool $stopping = false;

    public function __construct(
        private readonly HttpServer $httpServer,
        private readonly Swoole $swoole,
        private readonly WebSocketFrames $frames,
        private readonly Handshakes $handshakes,
        private readonly Handlers $handlers,
        private readonly ConnectionTable $table,
        private readonly WebSocketSettings $settings,
        private readonly RequestHandler $kernelRequestHandler,
        private readonly CoWrapper $coWrapper,
        private readonly WebSocketMetrics $metrics,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?ConnectionLog $connectionLog = null,
    ) {
        $this->handshakes->onUpgraded($this->upgraded(...));
    }

    /**
     * An upgrade request on the WebSocket port. A path without a handler is answered 404 here; any other goes
     * through the kernel as a request, and whatever the kernel answers is sent - the upgrade included.
     */
    public function onHandshake(SwooleRequest $request, SwooleResponse $response): void
    {
        $path = (string) ($request->server['request_uri'] ?? '/');

        if (!$this->handlers->has($path)) {
            $this->refuse($response, 404, 'No WebSocket handler for this path.');

            return;
        }

        if ($this->stopping || $this->table->count() >= $this->settings->maxConnections()) {
            $this->refuse($response, 503, 'The server takes no more WebSocket connections now.');

            return;
        }

        $connectionId = $request->fd;
        $this->handshakes->begin(new PendingHandshake($connectionId, $path));

        try {
            $this->kernelRequestHandler->handle($request, $response);
        } finally {
            $this->handshakes->end();
            $connection = $this->opening[$connectionId] ?? null;
            unset($this->opening[$connectionId]);
        }

        if ($connection === null) {
            $this->metrics->handshakeRefused();
            $this->dropIfUpgraded($connectionId);

            return;
        }

        if (!$connection->isOpen()) {
            // gone before its handler heard of it: there is nothing to open, and so nothing to close
            $connection->markBusy(false);

            return;
        }

        $this->spawn(function () use ($connection): void {
            $this->runInOrder(
                $connection,
                static fn(WebSocketHandler $handler) => $handler->onOpen($connection),
            );
        });
    }

    /**
     * A request on the WebSocket port that asks for no upgrade.
     */
    public function onRequest(SwooleRequest $request, SwooleResponse $response): void
    {
        $response->header('Upgrade', 'websocket');
        $response->header('Connection', 'Upgrade');
        $this->refuse($response, 426, 'This port takes WebSocket connections only.');
    }

    public function onMessage(Server $server, SwooleFrame $frame): void
    {
        $connection = $this->connections[$frame->fd] ?? null;

        if ($connection === null) {
            $this->dropUnknown($frame->fd);

            return;
        }

        $connection->seen(microtime(true));

        switch ($frame->opcode) {
            case WebSocketFrames::OPCODE_PING:
                $server->send($frame->fd, $this->frames->pong($frame->data));

                return;
            case WebSocketFrames::OPCODE_PONG:
                return;
            case WebSocketFrames::OPCODE_CLOSE:
                // The engine answers the close frame and ends the connection; its close event follows.
                $connection->closingWith($this->peerCloseReason($frame));

                return;
        }

        if (!$connection->isOpen()) {
            return;
        }

        $size = strlen($frame->data);
        $this->metrics->frameIn($size);

        if ($size > $this->settings->maxFrameSize()) {
            $this->shut($connection, CloseReason::MESSAGE_TOO_BIG, 'Message too big');

            return;
        }

        $message = new Frame($frame->data, $frame->opcode === WebSocketFrames::OPCODE_BINARY);
        $callback = static fn(WebSocketHandler $handler) => $handler->onMessage($connection, $message);

        if ($this->inCoroutine() && $this->handlers->isConcurrent($connection->path())) {
            $this->coWrapper->defer();
            $this->call($connection, $callback);

            return;
        }

        if ($connection->isBusy()) {
            if (!$connection->enqueue($message, $this->settings->maxPendingMessages())) {
                $this->shut($connection, CloseReason::TRY_AGAIN_LATER, 'Too many messages waiting');
            }

            return;
        }

        $connection->markBusy(true);
        $this->runInOrder($connection, $callback);
    }

    /**
     * The engine says a connection of the port is over, whoever ended it.
     */
    public function onClose(Server $server, int $connectionId): void
    {
        $connection = $this->connections[$connectionId] ?? null;

        if ($connection === null) {
            // not ours, or not a connection at all: a request answered 426, a refused handshake
            $this->table->remove($connectionId);

            return;
        }

        $closing = $this->table->closing($connectionId);
        $reason = $connection->closeReason();

        if ($reason === null && $closing !== null) {
            // closed from another worker, which left the reason in the table
            $reason = new CloseReason($closing[0], $closing[1]);
        }

        $this->ended($connection, $reason ?? new CloseReason(CloseReason::ABNORMAL, '', true));
    }

    public function onBufferFull(Server $server, int $connectionId): void
    {
        $connection = $this->connections[$connectionId] ?? null;

        if ($connection === null) {
            return;
        }

        $connection->markWritable(false);
        $this->table->markWritable($connectionId, false);
    }

    public function onBufferEmpty(Server $server, int $connectionId): void
    {
        $connection = $this->connections[$connectionId] ?? null;

        if ($connection === null || !$connection->hadFullBuffer()) {
            return;
        }

        $connection->markWritable(true);
        $this->table->markWritable($connectionId, true);

        if (!$connection->isOpen()) {
            return;
        }

        $handler = $this->handler($connection);

        if (!$handler instanceof WritableAwareHandler) {
            return;
        }

        $this->spawn(function () use ($connection): void {
            if ($this->inCoroutine()) {
                $this->coWrapper->defer();
            }

            $this->call($connection, static function (WebSocketHandler $handler) use ($connection): void {
                if (!$handler instanceof WritableAwareHandler) {
                    return;
                }

                $handler->onWritable($connection);
            });
        });
    }

    /**
     * Starts what a worker does on its own: pinging its connections and closing the silent ones.
     *
     * The timer runs even with no ping and no idle timeout configured. A worker in process mode holds nothing of
     * its connections in its event loop, and the engine only raises onWorkerExit - where connections are closed
     * while coroutines can still run - for a worker whose loop still holds something.
     *
     * @param int $workerId the id of the worker this is called in
     */
    public function startWorker(int $workerId): void
    {
        if ($this->heartbeatTimer !== null) {
            return;
        }

        $this->stopping = false;

        // What a worker with this id left behind when it died without closing its connections. In process mode
        // they are still open, and their frames would come here.
        foreach ([...$this->table->connectionIdsOfWorker($workerId)] as $connectionId) {
            $this->dropUnknown($connectionId);
        }

        $timer = $this->swoole->tick($this->settings->heartbeatIntervalMs() ?? 5000, $this->beat(...));
        $this->heartbeatTimer = is_int($timer) ? $timer : null;
    }

    /**
     * The worker is going - reloaded, stopped, or past its request limit: its connections are closed with 1012 and
     * their handlers told. Safe to call more than once.
     */
    public function stopWorker(): void
    {
        $this->stopping = true;

        if ($this->heartbeatTimer !== null) {
            $this->swoole->clearTimer($this->heartbeatTimer);
            $this->heartbeatTimer = null;
        }

        foreach ($this->connections as $connection) {
            $this->shut($connection, CloseReason::SERVICE_RESTART, 'Service restart');
        }
    }

    public function send(ServerConnection $connection, string $data, bool $binary): bool
    {
        if (!$connection->isWritable()) {
            $this->metrics->pushRefused();

            return false;
        }

        if (!$this->server()->send($connection->id(), $this->frames->message($data, $binary))) {
            $this->metrics->pushRefused();

            return false;
        }

        $this->metrics->frameOut(strlen($data));

        return true;
    }

    public function shut(ServerConnection $connection, int $code, string $reason): void
    {
        if (!$connection->isOpen()) {
            return;
        }

        // Known before the engine is asked to close: its close event may be raised from within that very call.
        $closeReason = new CloseReason($code, $reason);
        $connection->closingWith($closeReason);

        $server = $this->server();
        $server->send($connection->id(), $this->frames->close($code, $reason));
        $server->close($connection->id());

        // Not left to the engine's close event alone: a worker on its way out may never see it.
        $this->ended($connection, $closeReason);
    }

    /**
     * How many connections this worker holds.
     */
    public function connectionCount(): int
    {
        return count($this->connections);
    }

    public function connection(int $connectionId): ?ServerConnection
    {
        return $this->connections[$connectionId] ?? null;
    }

    /**
     * The kernel's upgrade response has just been sent for a handshake: from here on the client may send frames,
     * so the connection exists before anything else runs. Its onOpen() follows when the handshake's request is
     * done.
     */
    private function upgraded(PendingHandshake $handshake, object $upgrade): void
    {
        if (!$upgrade instanceof WebSocketUpgrade) {
            return;
        }

        $connectionId = $handshake->connectionId();
        $server = $this->server();
        $pathIndex = $this->handlers->indexOf($handshake->path());

        if ($pathIndex === null || !$this->table->add($connectionId, $pathIndex, $server->worker_id)) {
            $server->send(
                $connectionId,
                $this->frames->close(CloseReason::TRY_AGAIN_LATER, 'Too many connections'),
            );
            $server->close($connectionId);

            return;
        }

        $this->connections[$connectionId] = $this->opening[$connectionId] = new ServerConnection(
            $connectionId,
            $handshake->path(),
            $upgrade->request(),
            $upgrade->token(),
            $upgrade->subprotocol(),
            $this,
            microtime(true),
        );
        $this->metrics->opened();
    }

    private function ended(ServerConnection $connection, CloseReason $reason): void
    {
        if (!$connection->end($reason)) {
            return;
        }

        unset($this->connections[$connection->id()]);
        $this->table->remove($connection->id());
        $this->metrics->closed($reason->code());

        if ($connection->isBusy()) {
            // the callback that is running announces the close when it returns: see next()
            return;
        }

        $this->announceClose($connection);
    }

    private function announceClose(ServerConnection $connection): void
    {
        if (!$connection->takeCloseAnnouncement()) {
            return;
        }

        $reason = $connection->closeReason() ?? new CloseReason(CloseReason::ABNORMAL, '', true);

        $this->spawn(function () use ($connection, $reason): void {
            if ($this->inCoroutine()) {
                $this->coWrapper->defer();
            }

            $this->call($connection, static fn(WebSocketHandler $handler) => $handler->onClose($connection, $reason));
            $this->connectionLog?->closed($connection, $reason, microtime(true));
        });
    }

    /**
     * Runs a callback of a connection that takes its callbacks one after another, and goes on with what arrived
     * meanwhile once it has returned - and, in a coroutine, once the coroutine's pooled services are given back:
     * deferred calls run last in, first out.
     *
     * @param Closure(WebSocketHandler): void $callback
     */
    private function runInOrder(ServerConnection $connection, Closure $callback): void
    {
        if (!$this->inCoroutine()) {
            $this->call($connection, $callback);
            $this->next($connection);

            return;
        }

        Co::defer(function () use ($connection): void {
            $this->next($connection);
        });
        $this->coWrapper->defer();
        $this->call($connection, $callback);
    }

    private function next(ServerConnection $connection): void
    {
        if (!$connection->isOpen()) {
            $connection->markBusy(false);
            $this->announceClose($connection);

            return;
        }

        $message = $connection->dequeue();

        if ($message === null) {
            $connection->markBusy(false);

            return;
        }

        $this->spawn(function () use ($connection, $message): void {
            $this->runInOrder(
                $connection,
                static fn(WebSocketHandler $handler) => $handler->onMessage($connection, $message),
            );
        });
    }

    /**
     * @param Closure(WebSocketHandler): void $callback
     */
    private function call(ServerConnection $connection, Closure $callback): void
    {
        try {
            $callback($this->handlers->get($connection->path()));
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf('WebSocket handler of "%s" failed: %s', $connection->path(), $throwable->getMessage()),
                ['exception' => $throwable, 'connection' => $connection->id()],
            );
            $this->shut($connection, CloseReason::INTERNAL_ERROR, 'Internal error');
        }
    }

    private function handler(ServerConnection $connection): ?WebSocketHandler
    {
        try {
            return $this->handlers->get($connection->path());
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Runs in a coroutine of its own where the worker is in one, and right here where it is not.
     *
     * @param Closure(): void $callable
     */
    private function spawn(Closure $callable): void
    {
        if ($this->inCoroutine()) {
            go($callable);

            return;
        }

        $callable();
    }

    private function inCoroutine(): bool
    {
        return $this->swoole->getCoroutineId() !== -1;
    }

    private function beat(): void
    {
        $now = microtime(true);
        $idleTimeout = $this->settings->idleTimeout();
        $pingInterval = $this->settings->pingInterval();
        $server = null;

        foreach ($this->connections as $connection) {
            if ($idleTimeout > 0 && $now - $connection->lastSeenAt() >= $idleTimeout) {
                $this->shut($connection, CloseReason::GOING_AWAY, 'Idle timeout');

                continue;
            }

            if ($pingInterval <= 0 || $now - $connection->lastPingAt() < $pingInterval) {
                continue;
            }

            $connection->pinged($now);
            $server ??= $this->server();
            $server->send($connection->id(), $this->frames->ping());
        }
    }

    private function refuse(SwooleResponse $response, int $status, string $message): void
    {
        $this->metrics->handshakeRefused();
        $response->status($status);
        $response->header('Content-Type', 'text/plain');
        $response->end($message);
    }

    /**
     * A frame for a connection this worker does not know: one the worker before it had, in process mode, where
     * connections outlive a worker that died. Nothing of it is left to go on with.
     */
    private function dropUnknown(int $connectionId): void
    {
        $server = $this->server();

        if ($this->table->has($connectionId)) {
            $server->send($connectionId, $this->frames->close(CloseReason::SERVICE_RESTART, 'Service restart'));
            $this->table->remove($connectionId);
            $this->metrics->closed(CloseReason::SERVICE_RESTART);
        }

        $server->close($connectionId);
    }

    /**
     * A 101 went out that was not the bundle's upgrade response - something replaced it on the way. The engine
     * has the connection as a WebSocket now and nothing would ever handle it.
     */
    private function dropIfUpgraded(int $connectionId): void
    {
        $server = $this->server();
        $info = $server->getClientInfo($connectionId);

        if (!is_array($info) || ($info['websocket_status'] ?? 0) !== self::ENGINE_STATUS_ACTIVE) {
            return;
        }

        $server->close($connectionId);
    }

    private function peerCloseReason(SwooleFrame $frame): CloseReason
    {
        if (!$frame instanceof CloseFrame || $frame->code <= 0) {
            return new CloseReason(CloseReason::NO_STATUS, '', true);
        }

        return new CloseReason($frame->code, $frame->reason, true);
    }

    private function server(): Server
    {
        return $this->httpServer->getServer();
    }
}
