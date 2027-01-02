<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Metrics\Formatter;

use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Metrics\Formatter\OpenMetricsFormatter;
use SwooleBundle\SwooleBundle\Metrics\Metrics;
use SwooleBundle\SwooleBundle\Metrics\MetricsProvider;

final class OpenMetricsFormatterTest extends TestCase
{
    private const array RAW_METRICS = [
        'date' => '2020-01-01T00:00:00+00:00',
        'server' => [
            'start_time' => 0,
            'worker_num' => 106,
            'idle_worker_num' => 108,
            'request_count' => 101,
            'connection_num' => 103,
            'accept_count' => 104,
            'abort_count' => 105,
            'coroutine_num' => 109,
            'tasking_num' => 110,
        ],
    ];

    public function testContentTypeIsOpenMetrics(): void
    {
        $formatter = new OpenMetricsFormatter($this->fixedMetricsProvider());

        self::assertSame('application/openmetrics-text; version=1.0.0; charset=utf-8', $formatter->contentType());
    }

    public function testSupportsOpenMetricsAcceptHeader(): void
    {
        $formatter = new OpenMetricsFormatter($this->fixedMetricsProvider());

        self::assertTrue($formatter->supports('application/openmetrics-text; version=1.0.0'));
        self::assertTrue($formatter->supports('text/plain, application/openmetrics-text, */*'));
        self::assertFalse($formatter->supports('application/json'));
        self::assertFalse($formatter->supports('*/*'));
        self::assertFalse($formatter->supports(''));
    }

    public function testFormatsMetricsAsOpenMetricsText(): void
    {
        $formatter = new OpenMetricsFormatter($this->fixedMetricsProvider());

        $expected = <<<'OPENMETRICS'
            # TYPE swoole_uptime_seconds gauge
            # HELP swoole_uptime_seconds Time in seconds since the server start.
            swoole_uptime_seconds 102
            # TYPE swoole_requests counter
            # HELP swoole_requests Number of requests handled by the server.
            swoole_requests_total 101
            # TYPE swoole_connections_active gauge
            # HELP swoole_connections_active Number of currently open connections.
            swoole_connections_active 103
            # TYPE swoole_connections_accepted counter
            # HELP swoole_connections_accepted Number of connections accepted by the server.
            swoole_connections_accepted_total 104
            # TYPE swoole_connections_closed counter
            # HELP swoole_connections_closed Number of connections closed by the server.
            swoole_connections_closed_total 105
            # TYPE swoole_workers_total gauge
            # HELP swoole_workers_total Number of worker processes.
            swoole_workers_total 106
            # TYPE swoole_workers_active gauge
            # HELP swoole_workers_active Number of worker processes currently handling requests.
            swoole_workers_active 107
            # TYPE swoole_workers_idle gauge
            # HELP swoole_workers_idle Number of idle worker processes.
            swoole_workers_idle 108
            # TYPE swoole_coroutines_running gauge
            # HELP swoole_coroutines_running Number of currently running coroutines.
            swoole_coroutines_running 109
            # TYPE swoole_tasks_queued gauge
            # HELP swoole_tasks_queued Number of tasks waiting in the task queue.
            swoole_tasks_queued 110
            # EOF

            OPENMETRICS;

        self::assertSame($expected, $formatter->format(self::RAW_METRICS));
    }

    public function testOmitsEventLoopLagWhenNotAvailable(): void
    {
        $formatter = new OpenMetricsFormatter($this->fixedMetricsProvider());

        $output = $formatter->format(self::RAW_METRICS);

        self::assertStringNotContainsString('swoole_event_loop_lag', $output);
    }

    public function testFormatsEventLoopLagWhenPresent(): void
    {
        $formatter = new OpenMetricsFormatter($this->lagMetricsProvider());

        $output = $formatter->format(self::RAW_METRICS);

        $expected = <<<'OPENMETRICS'
            # TYPE swoole_event_loop_lag_milliseconds gauge
            # HELP swoole_event_loop_lag_milliseconds Current event loop lag in milliseconds.
            swoole_event_loop_lag_milliseconds 2.5
            # TYPE swoole_event_loop_lag_max_milliseconds gauge
            # HELP swoole_event_loop_lag_max_milliseconds Maximum event loop lag in milliseconds since the server start.
            swoole_event_loop_lag_max_milliseconds 120
            # TYPE swoole_event_loop_lag_avg_milliseconds gauge
            # HELP swoole_event_loop_lag_avg_milliseconds Average event loop lag in milliseconds.
            swoole_event_loop_lag_avg_milliseconds 4
            # EOF

            OPENMETRICS;

        self::assertStringContainsString($expected, $output);
    }

    public function testAddsTheWebSocketPortsNumbersWhereTheServerHasOne(): void
    {
        $formatter = new OpenMetricsFormatter($this->fixedMetricsProvider());

        $without = $formatter->format(self::RAW_METRICS);
        self::assertStringNotContainsString('swoole_websocket_', $without);

        $with = $formatter->format(self::RAW_METRICS + ['websocket' => [
            'connections_open' => 3,
            'connections_opened' => 10,
            'connections_closed' => 7,
            'connections_closed_by_code' => [1000 => 5, 1012 => 2],
            'handshakes_refused' => 4,
            'frames_in' => 100,
            'frames_out' => 200,
            'bytes_in' => 1000,
            'bytes_out' => 2000,
            'pushes_refused' => 1,
        ]]);

        self::assertStringStartsWith(substr($without, 0, -strlen("# EOF\n")), $with);
        self::assertStringEndsWith("swoole_websocket_pushes_refused_total 1\n# EOF\n", $with);

        $expectedLines = [
            '# TYPE swoole_websocket_connections_open gauge',
            'swoole_websocket_connections_open 3',
            '# TYPE swoole_websocket_connections_opened counter',
            'swoole_websocket_connections_opened_total 10',
            '# TYPE swoole_websocket_connections_closed counter',
            '# HELP swoole_websocket_connections_closed Number of WebSocket connections closed, by close code.',
            'swoole_websocket_connections_closed_total{code="1000"} 5',
            'swoole_websocket_connections_closed_total{code="1012"} 2',
            'swoole_websocket_handshakes_refused_total 4',
            'swoole_websocket_frames_received_total 100',
            'swoole_websocket_frames_sent_total 200',
            'swoole_websocket_bytes_received_total 1000',
            'swoole_websocket_bytes_sent_total 2000',
        ];
        $position = 0;

        foreach ($expectedLines as $line) {
            $found = strpos($with, $line . "\n", $position);
            self::assertNotFalse($found, sprintf('"%s" is missing, or out of order.', $line));
            $position = $found;
        }
    }

    private function fixedMetricsProvider(): MetricsProvider
    {
        return new class implements MetricsProvider {
            /**
             * @param array<mixed> $metricsData
             */
            public function fromMetricsData(array $metricsData): Metrics
            {
                return new Metrics(
                    requestCount: 101,
                    upTimeInSeconds: 102,
                    activeConnections: 103,
                    acceptedConnections: 104,
                    closedConnections: 105,
                    totalWorkers: 106,
                    activeWorkers: 107,
                    idleWorkers: 108,
                    runningCoroutines: 109,
                    tasksInQueue: 110,
                );
            }
        };
    }

    private function lagMetricsProvider(): MetricsProvider
    {
        return new class implements MetricsProvider {
            /**
             * @param array<mixed> $metricsData
             */
            public function fromMetricsData(array $metricsData): Metrics
            {
                return new Metrics(
                    requestCount: 101,
                    upTimeInSeconds: 102,
                    activeConnections: 103,
                    acceptedConnections: 104,
                    closedConnections: 105,
                    totalWorkers: 106,
                    activeWorkers: 107,
                    idleWorkers: 108,
                    runningCoroutines: 109,
                    tasksInQueue: 110,
                    eventLoopLagMs: 2.5,
                    maxEventLoopLagMs: 120.0,
                    avgEventLoopLagMs: 4.0,
                );
            }
        };
    }
}
