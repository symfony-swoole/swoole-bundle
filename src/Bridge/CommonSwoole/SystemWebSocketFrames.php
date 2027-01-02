<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\CommonSwoole;

use SwooleBundle\SwooleBundle\Bridge\OpenSwoole\WebSocketFrames as OpenSwooleWebSocketFrames;
use SwooleBundle\SwooleBundle\Bridge\Swoole\WebSocketFrames as SwooleWebSocketFrames;
use SwooleBundle\SwooleBundle\Common\Adapter\WebSocketFrames;
use SwooleBundle\SwooleBundle\Common\System\System;

/**
 * Picks the frame packing of the loaded extension.
 */
final readonly class SystemWebSocketFrames
{
    public static function create(System $system): WebSocketFrames
    {
        return $system->extension()->isOpenSwoole() ? new OpenSwooleWebSocketFrames() : new SwooleWebSocketFrames();
    }
}
