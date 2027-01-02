<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Assert\Assertion;
use Swoole\Http\Server;
use Swoole\Server\Port;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\Server\Configurator\Configurator;

/**
 * Turns the listener of the WebSocket socket into a WebSocket port: its protocol, its limits and its callbacks.
 *
 * The server object stays the engine's HTTP server and the main port is not touched. A listener answers with its
 * own callbacks before the server's, so everything set here is the port's alone - including the request callback,
 * without which a request for no upgrade on this port would reach the application's.
 *
 * @internal
 */
final readonly class WithWebSocketServer implements Configurator
{
    public function __construct(
        private Sockets $sockets,
        private WebSocketServer $webSocketServer,
        private WebSocketSettings $settings,
        private ConnectionTable $table,
        private WebSocketMetrics $metrics,
    ) {}

    public function configure(Server $server): void
    {
        if (!$this->sockets->hasWebSocketSocket()) {
            return;
        }

        $port = $this->findPort($server, $this->sockets->getWebSocketSocket()->port());

        // Before the fork: every worker shares what is allocated here.
        $this->table->create();
        $this->metrics->create();

        $port->set([
            'open_http_protocol' => true,
            'open_websocket_protocol' => true,
            // The three kinds of control frames come to the message callback: the close frame for its code and
            // reason, ping and pong as signs of life.
            'open_websocket_close_frame' => true,
            'open_websocket_ping_frame' => true,
            'open_websocket_pong_frame' => true,
            // Both engines reset a connection that sends more than this, with no close frame. Twice the limit
            // leaves the bundle room to answer a message over max_frame_size with 1009 itself.
            'package_max_length' => 2 * $this->settings->maxFrameSize(),
            'buffer_high_watermark' => $this->settings->bufferHighWatermark(),
            'buffer_low_watermark' => $this->settings->bufferLowWatermark(),
        ]);

        $port->on('handshake', $this->webSocketServer->onHandshake(...));
        $port->on('request', $this->webSocketServer->onRequest(...));
        $port->on('message', $this->webSocketServer->onMessage(...));
        $port->on('close', $this->webSocketServer->onClose(...));
        $port->on('bufferFull', $this->webSocketServer->onBufferFull(...));
        $port->on('bufferEmpty', $this->webSocketServer->onBufferEmpty(...));
    }

    private function findPort(Server $server, int $number): Port
    {
        $found = null;

        foreach ($server->ports as $port) {
            if ($port->port !== $number) {
                continue;
            }

            $found = $port;
        }

        Assertion::isInstanceOf(
            $found,
            Port::class,
            sprintf('The server has no listener on the WebSocket port %d.', $number),
        );

        return $found;
    }
}
