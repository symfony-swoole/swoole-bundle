<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Helper;

use RuntimeException;
use Swoole\Coroutine\Http\Client;
use Swoole\WebSocket\CloseFrame;
use Swoole\WebSocket\Frame;

/**
 * A WebSocket client for the feature tests, on the engine's own coroutine client. It is handed every frame the
 * server sends, control frames included, and answers none of them on its own: what a test sees is what came.
 */
final readonly class WebSocketTestClient
{
    public const int OPCODE_TEXT = 1;
    public const int OPCODE_BINARY = 2;
    public const int OPCODE_CLOSE = 8;
    public const int OPCODE_PING = 9;
    public const int OPCODE_PONG = 10;

    /**
     * How long an answer of the server is waited for, in seconds. A wait ends as soon as the answer is there, so
     * these only say when to give up.
     */
    private const float PATIENCE = 5.0;

    /**
     * With coverage on, a server writes what it measured when a request ends, and the handshake is a request: its
     * connection opens once that is written, which takes seconds under Xdebug and longer on a busy machine.
     */
    private const float PATIENCE_WITH_COVERAGE = 120.0;

    private function __construct(
        private Client $client,
        private bool $upgraded,
    ) {}

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $settings
     */
    public static function connect(
        int $port,
        string $path,
        array $headers = [],
        array $settings = [],
        ?float $timeout = null,
    ): self {
        $client = new Client('localhost', $port);
        $client->set($settings + [
            'timeout' => $timeout ?? self::patience(),
            'open_websocket_close_frame' => true,
            'open_websocket_ping_frame' => true,
            'open_websocket_pong_frame' => true,
        ]);

        if ($headers !== []) {
            $client->setHeaders($headers);
        }

        return new self($client, $client->upgrade($path));
    }

    /**
     * How long to wait for something the server is about to send before giving up on it.
     */
    public static function patience(): float
    {
        return getenv('COVERAGE') !== false
            ? self::PATIENCE_WITH_COVERAGE
            : self::PATIENCE * TestToken::timeoutFactor();
    }

    /**
     * Whether the server answered the handshake with the upgrade.
     */
    public function isUpgraded(): bool
    {
        return $this->upgraded;
    }

    /**
     * The status of the handshake's answer: 101 for an upgrade.
     */
    public function statusCode(): int
    {
        return (int) $this->client->statusCode;
    }

    public function body(): string
    {
        return (string) $this->client->body;
    }

    public function header(string $name): ?string
    {
        $value = $this->client->headers[strtolower($name)] ?? null;

        return is_string($value) ? $value : null;
    }

    public function send(string $data, int $opcode = self::OPCODE_TEXT): bool
    {
        return (bool) $this->client->push($data, $opcode);
    }

    public function sendClose(int $code, string $reason = ''): bool
    {
        $frame = new CloseFrame();
        $frame->code = $code;
        $frame->reason = $reason;

        return (bool) $this->client->push($frame);
    }

    /**
     * The next frame, or null where none came in time or the connection is gone.
     */
    public function receive(?float $timeout = null): ?Frame
    {
        $frame = $this->client->recv($timeout ?? self::patience());

        return $frame instanceof Frame ? $frame : null;
    }

    /**
     * The next text or binary frame's data; pings and pongs on the way are skipped.
     */
    public function receiveData(?float $timeout = null): string
    {
        $deadline = microtime(true) + ($timeout ?? self::patience());

        do {
            $frame = $this->receive(max(0.01, $deadline - microtime(true)));

            if ($frame === null) {
                throw new RuntimeException('No message came from the WebSocket server in time.');
            }

            if ($frame->opcode === self::OPCODE_CLOSE) {
                throw new RuntimeException('The WebSocket server closed the connection instead of sending a message.');
            }
        } while ($frame->opcode !== self::OPCODE_TEXT && $frame->opcode !== self::OPCODE_BINARY);

        return $frame->data;
    }

    /**
     * Waits for the server's close frame, skipping anything sent before it, and answers its status code - or null
     * where the connection went without one.
     */
    public function receiveCloseCode(?float $timeout = null): ?int
    {
        $deadline = microtime(true) + ($timeout ?? self::patience());

        while (microtime(true) < $deadline) {
            $frame = $this->receive(max(0.01, $deadline - microtime(true)));

            if ($frame === null) {
                return null;
            }

            if ($frame instanceof CloseFrame) {
                return $frame->code;
            }
        }

        return null;
    }

    public function isConnected(): bool
    {
        return (bool) $this->client->connected;
    }

    /**
     * Drops the connection without a close frame.
     */
    public function disconnect(): void
    {
        $this->client->close();
    }
}
