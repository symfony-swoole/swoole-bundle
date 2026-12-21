<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Messenger;

use Swoole\Http\Server;

/**
 * A Swoole HTTP server whose taskworker flag a test can set.
 *
 * One instance, reconfigured rather than rebuilt: constructing a Swoole server binds its port, so a
 * fresh one per test case would collide with itself.
 */
final class TaskWorkerSenderServerMock extends Server
{
    private static ?self $instance = null;

    private function __construct()
    {
        parent::__construct('localhost', 31998);
    }

    public static function make(bool $taskworker): self
    {
        $server = self::$instance ??= new self();
        $server->taskworker = $taskworker;

        return $server;
    }
}
