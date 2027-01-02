<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Swoole\Table;

/**
 * Counts what the WebSocket port does, in memory every worker shares, so any of them can report the whole
 * server's numbers.
 *
 * @internal
 * @phpstan-type WebSocketMetricsShape = array{
 *   connections_open: int,
 *   connections_opened: int,
 *   connections_closed: int,
 *   connections_closed_by_code: array<int, int>,
 *   handshakes_refused: int,
 *   frames_in: int,
 *   frames_out: int,
 *   bytes_in: int,
 *   bytes_out: int,
 *   pushes_refused: int,
 * }
 */
final class WebSocketMetrics
{
    private const string CLOSED_PREFIX = 'closed_';
    private const array COUNTERS = [
        'connections_opened',
        'connections_closed',
        'handshakes_refused',
        'frames_in',
        'frames_out',
        'bytes_in',
        'bytes_out',
        'pushes_refused',
    ];

    private ?Table $table = null;

    public function __construct(private readonly ConnectionTable $connections) {}

    /**
     * Allocates the counters. Called in the master process, before the server starts.
     */
    public function create(): void
    {
        if ($this->table !== null) {
            return;
        }

        // the counters above, and one row per close code seen
        $table = new Table(256);
        $table->column('value', Table::TYPE_INT);
        $table->create();

        $this->table = $table;
    }

    public function opened(): void
    {
        $this->add('connections_opened');
    }

    public function closed(int $code): void
    {
        $this->add('connections_closed');
        $this->add(self::CLOSED_PREFIX . $code);
    }

    public function handshakeRefused(): void
    {
        $this->add('handshakes_refused');
    }

    public function frameIn(int $bytes): void
    {
        $this->add('frames_in');
        $this->add('bytes_in', $bytes);
    }

    public function frameOut(int $bytes): void
    {
        $this->add('frames_out');
        $this->add('bytes_out', $bytes);
    }

    public function pushRefused(): void
    {
        $this->add('pushes_refused');
    }

    /**
     * @return WebSocketMetricsShape
     */
    public function toArray(): array
    {
        $values = array_fill_keys(self::COUNTERS, 0);
        $closedByCode = [];

        if ($this->table !== null) {
            /** @var array{value: int} $row */
            foreach ($this->table as $name => $row) {
                if (!is_string($name)) {
                    continue;
                }

                if (str_starts_with($name, self::CLOSED_PREFIX)) {
                    $closedByCode[(int) substr($name, strlen(self::CLOSED_PREFIX))] = $row['value'];

                    continue;
                }

                $values[$name] = $row['value'];
            }
        }

        ksort($closedByCode);

        return [
            'connections_open' => $this->connections->count(),
            'connections_opened' => $values['connections_opened'],
            'connections_closed' => $values['connections_closed'],
            'connections_closed_by_code' => $closedByCode,
            'handshakes_refused' => $values['handshakes_refused'],
            'frames_in' => $values['frames_in'],
            'frames_out' => $values['frames_out'],
            'bytes_in' => $values['bytes_in'],
            'bytes_out' => $values['bytes_out'],
            'pushes_refused' => $values['pushes_refused'],
        ];
    }

    private function add(string $name, int $by = 1): void
    {
        $this->table?->incr($name, 'value', $by);
    }
}
