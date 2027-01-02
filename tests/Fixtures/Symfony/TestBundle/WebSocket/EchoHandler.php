<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\WebSocket;

use RuntimeException;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\WebSocket\AsWebSocketHandler;
use SwooleBundle\SwooleBundle\WebSocket\CloseReason;
use SwooleBundle\SwooleBundle\WebSocket\Connection;
use SwooleBundle\SwooleBundle\WebSocket\Frame;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketConnections;
use SwooleBundle\SwooleBundle\WebSocket\WritableAwareHandler;

/**
 * Echoes frames, and does what the text commands the feature tests send it say.
 */
#[AsWebSocketHandler(path: '/ws/echo')]
#[AsWebSocketHandler(path: '/ws/secure')]
final readonly class EchoHandler implements WritableAwareHandler
{
    public function __construct(
        private WebSocketConnections $connections,
        private HttpServer $server,
        private Swoole $swoole,
        private EventJournal $journal,
    ) {}

    public function onOpen(Connection $connection): void
    {
        $connection->attributes()->set('refused', 0);
        $connection->attributes()->set('writable_calls', 0);
        $this->journal->record('open', $connection->path(), (string) $connection->id());
        $connection->push('open:' . ($connection->user()?->getUserIdentifier() ?? 'anonymous'));
    }

    public function onMessage(Connection $connection, Frame $frame): void
    {
        if ($frame->isBinary()) {
            $connection->push($frame->data(), true);

            return;
        }

        [$command, $argument] = explode(':', $frame->data(), 2) + [1 => ''];

        match ($command) {
            'whoami' => $connection->push(json_encode([
                'id' => $connection->id(),
                'path' => $connection->path(),
                'worker' => $this->server->getServer()->worker_id,
                'pid' => getmypid(),
                'user' => $connection->user()?->getUserIdentifier(),
                'subprotocol' => $connection->subprotocol(),
                'query' => $connection->request()->query->get('name'),
                'coroutine' => $this->swoole->getCoroutineId() !== -1,
            ], JSON_THROW_ON_ERROR)),
            'close' => $connection->close((int) $argument, 'asked to'),
            'slow' => $this->answerLate($connection, $argument),
            'push-to' => $this->pushTo($connection, $argument),
            'close-other' => $connection->push(
                'closed-other:' . var_export($this->connections->close((int) $argument, 4000, 'by a peer'), true),
            ),
            'broadcast' => $this->broadcast($connection, $argument),
            'count' => $connection->push('count:' . $this->connections->count($connection->path())),
            'burst' => $this->burst($connection, $argument),
            'stats' => $connection->push(json_encode([
                'refused' => $connection->attributes()->getInt('refused'),
                'writable_calls' => $connection->attributes()->getInt('writable_calls'),
                'writable' => $connection->isWritable(),
            ], JSON_THROW_ON_ERROR)),
            'throw' => throw new RuntimeException('The handler was asked to fail.'),
            default => $connection->push('echo:' . $frame->data()),
        };
    }

    public function onClose(Connection $connection, CloseReason $reason): void
    {
        $this->journal->record(
            'close',
            $connection->path(),
            (string) $connection->id(),
            (string) $reason->code(),
            $reason->byPeer() ? 'peer' : 'server',
            $connection->isOpen() ? 'open' : 'closed',
        );
    }

    public function onWritable(Connection $connection): void
    {
        $calls = $connection->attributes()->getInt('writable_calls') + 1;
        $connection->attributes()->set('writable_calls', $calls);
        $connection->push('writable:' . $calls);
    }

    /**
     * "slow:<milliseconds>:<tag>": answers after that long. With the runtime hooks on, the wait lets other
     * coroutines run.
     */
    private function answerLate(Connection $connection, string $argument): void
    {
        [$milliseconds, $tag] = explode(':', $argument, 2) + [1 => ''];
        usleep((int) $milliseconds * 1000);
        $connection->push('done:' . $tag);
    }

    /**
     * "push-to:<id>:<message>": sends to another connection through the server-wide list.
     */
    private function pushTo(Connection $connection, string $argument): void
    {
        [$id, $message] = explode(':', $argument, 2) + [1 => ''];
        $connection->push('pushed:' . var_export($this->connections->push((int) $id, $message), true));
    }

    private function broadcast(Connection $connection, string $message): void
    {
        $sent = 0;

        foreach ($this->connections->each($connection->path()) as $id) {
            if ($id === $connection->id()) {
                continue;
            }

            $sent += (int) $this->connections->push($id, 'broadcast:' . $message);
        }

        $connection->push('broadcasted:' . $sent);
    }

    /**
     * "burst:<frames>:<bytes>": pushes that many binary frames of that size, and counts the ones refused.
     */
    private function burst(Connection $connection, string $argument): void
    {
        [$frames, $bytes] = array_map(intval(...), explode(':', $argument, 2) + [1 => '1']);
        $payload = str_repeat('x', max(1, $bytes));
        $refused = $connection->attributes()->getInt('refused');

        for ($i = 0; $i < $frames; ++$i) {
            if ($connection->push($payload, true)) {
                continue;
            }

            ++$refused;
        }

        $connection->attributes()->set('refused', $refused);
    }
}
