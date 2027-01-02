<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Metrics\Formatter;

use SwooleBundle\SwooleBundle\Metrics\MetricsProvider;

/**
 * Formats server metrics using the OpenMetrics text exposition format,
 * consumable by Prometheus-compatible scrapers.
 *
 * @see https://github.com/prometheus/OpenMetrics/blob/main/specification/OpenMetrics.md
 * @phpstan-import-type MetricsShape from MetricsProvider
 */
final readonly class OpenMetricsFormatter implements MetricsFormatter
{
    private const string CONTENT_TYPE = 'application/openmetrics-text; version=1.0.0; charset=utf-8';

    private const string MEDIA_TYPE = 'application/openmetrics-text';

    public function __construct(
        private MetricsProvider $metricsProvider,
    ) {}

    public function supports(string $accept): bool
    {
        return str_contains($accept, self::MEDIA_TYPE);
    }

    public function contentType(): string
    {
        return self::CONTENT_TYPE;
    }

    /**
     * @param MetricsShape $metricsData
     */
    public function format(array $metricsData): string
    {
        $metrics = $this->metricsProvider->fromMetricsData($metricsData);

        $lines = [
            ...self::gauge(
                'swoole_uptime_seconds',
                'Time in seconds since the server start.',
                $metrics->upTimeInSeconds(),
            ),
            ...self::counter(
                'swoole_requests',
                'Number of requests handled by the server.',
                $metrics->requestCount(),
            ),
            ...self::gauge(
                'swoole_connections_active',
                'Number of currently open connections.',
                $metrics->activeConnections(),
            ),
            ...self::counter(
                'swoole_connections_accepted',
                'Number of connections accepted by the server.',
                $metrics->acceptedConnections(),
            ),
            ...self::counter(
                'swoole_connections_closed',
                'Number of connections closed by the server.',
                $metrics->closedConnections(),
            ),
            ...self::gauge(
                'swoole_workers_total',
                'Number of worker processes.',
                $metrics->totalWorkers(),
            ),
            ...self::gauge(
                'swoole_workers_active',
                'Number of worker processes currently handling requests.',
                $metrics->activeWorkers(),
            ),
            ...self::gauge(
                'swoole_workers_idle',
                'Number of idle worker processes.',
                $metrics->idleWorkers(),
            ),
            ...self::gauge(
                'swoole_coroutines_running',
                'Number of currently running coroutines.',
                $metrics->runningCoroutines(),
            ),
            ...self::gauge(
                'swoole_tasks_queued',
                'Number of tasks waiting in the task queue.',
                $metrics->tasksInQueue(),
            ),
            ...self::floatGauge(
                'swoole_event_loop_lag_milliseconds',
                'Current event loop lag in milliseconds.',
                $metrics->eventLoopLagMs(),
            ),
            ...self::floatGauge(
                'swoole_event_loop_lag_max_milliseconds',
                'Maximum event loop lag in milliseconds since the server start.',
                $metrics->maxEventLoopLagMs(),
            ),
            ...self::floatGauge(
                'swoole_event_loop_lag_avg_milliseconds',
                'Average event loop lag in milliseconds.',
                $metrics->avgEventLoopLagMs(),
            ),
        ];

        return implode('', [...$lines, ...self::webSocket($metricsData['websocket'] ?? null)]) . "# EOF\n";
    }

    /**
     * The WebSocket port's numbers, where the server has one.
     *
     * @param array<string, mixed>|null $webSocket
     * @return array<string>
     */
    private static function webSocket(?array $webSocket): array
    {
        if ($webSocket === null) {
            return [];
        }

        $value = static fn(string $key): int => is_int($webSocket[$key] ?? null) ? $webSocket[$key] : 0;
        $lines = [
            ...self::gauge(
                'swoole_websocket_connections_open',
                'Number of currently open WebSocket connections.',
                $value('connections_open'),
            ),
            ...self::counter(
                'swoole_websocket_connections_opened',
                'Number of WebSocket connections opened.',
                $value('connections_opened'),
            ),
            sprintf("# TYPE %s counter\n", 'swoole_websocket_connections_closed'),
            sprintf(
                "# HELP %s %s\n",
                'swoole_websocket_connections_closed',
                'Number of WebSocket connections closed, by close code.'
            ),
        ];

        $closedByCode = is_array($webSocket['connections_closed_by_code'] ?? null)
            ? $webSocket['connections_closed_by_code']
            : [];

        foreach ($closedByCode as $code => $count) {
            $lines[] = sprintf(
                "swoole_websocket_connections_closed_total{code=\"%d\"} %d\n",
                (int) $code,
                is_int($count) ? $count : 0,
            );
        }

        return [
            ...$lines,
            ...self::counter(
                'swoole_websocket_handshakes_refused',
                'Number of requests on the WebSocket port that opened no connection.',
                $value('handshakes_refused'),
            ),
            ...self::counter(
                'swoole_websocket_frames_received',
                'Number of messages received from WebSocket clients.',
                $value('frames_in'),
            ),
            ...self::counter(
                'swoole_websocket_frames_sent',
                'Number of messages sent to WebSocket clients.',
                $value('frames_out'),
            ),
            ...self::counter(
                'swoole_websocket_bytes_received',
                'Payload bytes received from WebSocket clients.',
                $value('bytes_in'),
            ),
            ...self::counter(
                'swoole_websocket_bytes_sent',
                'Payload bytes sent to WebSocket clients.',
                $value('bytes_out'),
            ),
            ...self::counter(
                'swoole_websocket_pushes_refused',
                'Number of pushes refused: the connection was gone or its send buffer full.',
                $value('pushes_refused'),
            ),
        ];
    }

    /**
     * @return array<string>
     */
    private static function gauge(string $name, string $help, int $value): array
    {
        return [
            sprintf("# TYPE %s gauge\n", $name),
            sprintf("# HELP %s %s\n", $name, $help),
            sprintf("%s %d\n", $name, $value),
        ];
    }

    /**
     * @return array<string>
     */
    private static function counter(string $name, string $help, int $value): array
    {
        return [
            sprintf("# TYPE %s counter\n", $name),
            sprintf("# HELP %s %s\n", $name, $help),
            sprintf("%s_total %d\n", $name, $value),
        ];
    }

    /**
     * @return array<string>
     */
    private static function floatGauge(string $name, string $help, ?float $value): array
    {
        if ($value === null) {
            return [];
        }

        return [
            sprintf("# TYPE %s gauge\n", $name),
            sprintf("# HELP %s %s\n", $name, $help),
            sprintf("%s %s\n", $name, self::formatFloat($value)),
        ];
    }

    private static function formatFloat(float $value): string
    {
        $formatted = rtrim(rtrim(number_format($value, 9, '.', ''), '0'), '.');

        return $formatted === '' ? '0' : $formatted;
    }
}
