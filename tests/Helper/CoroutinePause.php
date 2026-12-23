<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Helper;

use Closure;
use RuntimeException;
use Swoole\Coroutine\Channel;

/**
 * Holds up the running coroutine and nothing else, whichever runtime hooks are on. OpenSwoole's Coroutine::sleep()
 * takes whole seconds only.
 */
final class CoroutinePause
{
    public static function seconds(float $seconds): void
    {
        new Channel(1)->pop($seconds);
    }

    /**
     * For what has to come after something else, however slow the machine is.
     *
     * @param Closure(): bool $happened
     */
    public static function until(Closure $happened): void
    {
        $deadline = microtime(true) + 5;

        while (!$happened()) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('It has not happened in 5 seconds.');
            }

            self::seconds(0.001);
        }
    }
}
