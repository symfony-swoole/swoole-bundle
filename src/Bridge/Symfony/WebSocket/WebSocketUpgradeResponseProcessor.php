<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket;

use Swoole\Http\Response as SwooleResponse;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\ResponseProcessor;
use SwooleBundle\SwooleBundle\WebSocket\Server\Handshakes;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketUpgrade;
use Symfony\Component\HttpFoundation\Response as HttpFoundationResponse;

/**
 * Tells the WebSocket server that the kernel's upgrade response has been sent, as soon as it has: from then on the
 * client may send frames, so the connection has to be known before anything else of the request runs.
 */
final readonly class WebSocketUpgradeResponseProcessor implements ResponseProcessor
{
    public function __construct(
        private ResponseProcessor $decorated,
        private Handshakes $handshakes,
    ) {}

    public function process(HttpFoundationResponse $httpFoundationResponse, SwooleResponse $swooleResponse): void
    {
        $this->decorated->process($httpFoundationResponse, $swooleResponse);

        if (!$httpFoundationResponse instanceof WebSocketUpgrade) {
            return;
        }

        $this->handshakes->upgraded($httpFoundationResponse);
    }
}
