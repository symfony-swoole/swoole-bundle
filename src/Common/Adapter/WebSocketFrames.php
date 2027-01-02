<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Common\Adapter;

/**
 * Turns messages into the bytes of WebSocket frames, with the loaded engine's own packing.
 *
 * The bundle's server object is the engine's HTTP server, which has no push(): a frame goes to a connection of its
 * WebSocket port as packed bytes, through send().
 */
interface WebSocketFrames
{
    public const int OPCODE_TEXT = 1;
    public const int OPCODE_BINARY = 2;
    public const int OPCODE_CLOSE = 8;
    public const int OPCODE_PING = 9;
    public const int OPCODE_PONG = 10;

    public function message(string $data, bool $binary = false): string;

    public function ping(string $data = ''): string;

    public function pong(string $data = ''): string;

    /**
     * A close frame has to be packed from the engine's close frame object: both engines put a status code of their
     * own in front of a close frame packed from a string.
     */
    public function close(int $code, string $reason = ''): string;
}
