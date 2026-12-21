<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Messenger;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Swoole\Http\Server;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\Exception\CannotSendFromTaskWorkerException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\SwooleServerTaskSender;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use stdClass;
use Symfony\Component\Messenger\Envelope;

final class SwooleServerTaskSenderTest extends TestCase
{
    public function testSendingFromATaskWorkerThrowsAHelpfulException(): void
    {
        $sender = new SwooleServerTaskSender(
            $this->httpServerWith(TaskWorkerSenderServerMock::make(taskworker: true)),
        );

        $this->expectException(CannotSendFromTaskWorkerException::class);
        $this->expectExceptionMessage('Server->task() is only allowed in an event worker');
        $this->expectExceptionMessage('Route the message to another transport');

        $sender->send(new Envelope(new stdClass()));
    }

    private function httpServerWith(Server $server): HttpServer
    {
        $httpServer = (new ReflectionClass(HttpServer::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(HttpServer::class, 'server'))->setValue($httpServer, $server);

        return $httpServer;
    }
}
