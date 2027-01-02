<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use SwooleBundle\SwooleBundle\Server\Api\Api;

/**
 * Adds the WebSocket port's numbers to the metrics the API server reports.
 *
 * @internal
 */
final readonly class WebSocketMetricsApi implements Api
{
    public function __construct(
        private Api $decorated,
        private WebSocketMetrics $metrics,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function status(): array
    {
        return $this->decorated->status();
    }

    public function shutdown(): void
    {
        $this->decorated->shutdown();
    }

    public function reload(): void
    {
        $this->decorated->reload();
    }

    /**
     * {@inheritDoc}
     */
    public function metrics(): array
    {
        $metrics = $this->decorated->metrics();
        $metrics['websocket'] = $this->metrics->toArray();

        return $metrics;
    }
}
