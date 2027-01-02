<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Swoole\Table;

/**
 * The open WebSocket connections of the whole server, in memory every worker shares: which path each one is on,
 * which worker it belongs to, and whether it takes data.
 *
 * Made once, before the server forks its workers. It is what lets a worker tell a WebSocket connection of another
 * worker from any other connection of the server, and go over the connections of a path.
 *
 * @internal
 */
final class ConnectionTable
{
    private const int REASON_SIZE = 125;

    private ?Table $table = null;

    public function __construct(private readonly int $maxConnections) {}

    /**
     * Allocates the table. Called in the master process, before the server starts.
     */
    public function create(): void
    {
        if ($this->table !== null) {
            return;
        }

        // A table refuses rows well before every slot is taken, as its keys collide.
        $table = new Table((int) ceil($this->maxConnections * 1.25));
        $table->column('path', Table::TYPE_INT);
        $table->column('worker', Table::TYPE_INT);
        $table->column('writable', Table::TYPE_INT, 1);
        $table->column('close_code', Table::TYPE_INT);
        $table->column('close_reason', Table::TYPE_STRING, self::REASON_SIZE);
        $table->create();

        $this->table = $table;
    }

    /**
     * Answers false where the table has no room: the server then has max_connections connections open.
     */
    public function add(int $connectionId, int $pathIndex, int $workerId): bool
    {
        if ($this->table === null || $this->table->count() >= $this->maxConnections) {
            return false;
        }

        return $this->table->set((string) $connectionId, [
            'path' => $pathIndex,
            'worker' => $workerId,
            'writable' => 1,
            'close_code' => 0,
            'close_reason' => '',
        ]);
    }

    public function remove(int $connectionId): void
    {
        $this->table?->del((string) $connectionId);
    }

    public function has(int $connectionId): bool
    {
        return $this->table !== null && $this->table->exists((string) $connectionId);
    }

    public function workerOf(int $connectionId): ?int
    {
        $worker = $this->table?->get((string) $connectionId, 'worker');

        return is_int($worker) ? $worker : null;
    }

    public function isWritable(int $connectionId): bool
    {
        return $this->table?->get((string) $connectionId, 'writable') === 1;
    }

    public function markWritable(int $connectionId, bool $writable): void
    {
        if (!$this->has($connectionId)) {
            return;
        }

        $this->table?->set((string) $connectionId, ['writable' => (int) $writable]);
    }

    /**
     * Leaves the code and reason a connection is being closed with where its own worker finds them.
     */
    public function markClosing(int $connectionId, int $code, string $reason): void
    {
        if (!$this->has($connectionId)) {
            return;
        }

        $this->table?->set((string) $connectionId, [
            'close_code' => $code,
            'close_reason' => substr($reason, 0, self::REASON_SIZE - 1),
        ]);
    }

    /**
     * @return array{int, string}|null the code and reason left by markClosing(), or null where nothing was left
     */
    public function closing(int $connectionId): ?array
    {
        $row = $this->table?->get((string) $connectionId);

        if (!is_array($row)) {
            return null;
        }

        $code = $row['close_code'] ?? 0;
        $reason = $row['close_reason'] ?? '';

        if (!is_int($code) || $code === 0) {
            return null;
        }

        return [$code, is_string($reason) ? $reason : ''];
    }

    /**
     * @return iterable<int> the ids of the connections on the path with that index, or of all with null
     */
    public function connectionIds(?int $pathIndex = null): iterable
    {
        if ($this->table === null) {
            return;
        }

        /** @var array{path: int} $row */
        foreach ($this->table as $connectionId => $row) {
            if ($pathIndex !== null && $row['path'] !== $pathIndex) {
                continue;
            }

            if (!is_numeric($connectionId)) {
                continue;
            }

            yield (int) $connectionId;
        }
    }

    /**
     * @return iterable<int> the ids of the connections that belong to the worker with that id
     */
    public function connectionIdsOfWorker(int $workerId): iterable
    {
        if ($this->table === null) {
            return;
        }

        /** @var array{worker: int} $row */
        foreach ($this->table as $connectionId => $row) {
            if ($row['worker'] !== $workerId) {
                continue;
            }

            if (!is_numeric($connectionId)) {
                continue;
            }

            yield (int) $connectionId;
        }
    }

    public function count(?int $pathIndex = null): int
    {
        if ($this->table === null) {
            return 0;
        }

        if ($pathIndex === null) {
            return $this->table->count();
        }

        return iterator_count($this->connectionIds($pathIndex));
    }
}
