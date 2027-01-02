<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\OpenSwoole;

use OpenSwoole\WebSocket\CloseFrame;
use OpenSwoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Common\Adapter\WebSocketFrames as CommonWebSocketFrames;

final class WebSocketFrames implements CommonWebSocketFrames
{
    public function message(string $data, bool $binary = false): string
    {
        return Server::pack($data, $binary ? self::OPCODE_BINARY : self::OPCODE_TEXT);
    }

    public function ping(string $data = ''): string
    {
        return Server::pack($data, self::OPCODE_PING);
    }

    public function pong(string $data = ''): string
    {
        return Server::pack($data, self::OPCODE_PONG);
    }

    public function close(int $code, string $reason = ''): string
    {
        $frame = new CloseFrame();
        $frame->code = $code;
        $frame->reason = $reason;

        return Server::pack($frame);
    }
}
