<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Messenger;

use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use stdClass;
use Swoole\Server;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\TaskForwardingMessage;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\TaskForwardingPipeMessageHandler;
use SwooleBundle\SwooleBundle\Server\PipeMessageHandler\PipeMessageHandler;
use Symfony\Component\Messenger\Envelope;

final class TaskForwardingPipeMessageHandlerTest extends TestCase
{
    use ProphecyTrait;

    public function testThatItDispatchesForwardedEnvelopeAsTask(): void
    {
        $envelope = new Envelope(new stdClass());
        $server = $this->prophesize(Server::class);
        $server->task($envelope)->shouldBeCalledOnce();

        $decorated = $this->prophesize(PipeMessageHandler::class);
        $decorated->handle(Argument::cetera())->shouldNotBeCalled();

        $handler = new TaskForwardingPipeMessageHandler($decorated->reveal());
        $handler->handle($server->reveal(), 5, new TaskForwardingMessage($envelope));
    }

    public function testThatItPassesOtherMessagesToDecoratedHandler(): void
    {
        $message = 'other message';
        $server = $this->prophesize(Server::class);
        $server->task(Argument::cetera())->shouldNotBeCalled();

        $decorated = $this->prophesize(PipeMessageHandler::class);
        $decorated->handle($server->reveal(), 5, $message)->shouldBeCalledOnce();

        $handler = new TaskForwardingPipeMessageHandler($decorated->reveal());
        $handler->handle($server->reveal(), 5, $message);
    }

    public function testThatItIgnoresOtherMessagesWithoutDecoratedHandler(): void
    {
        $server = $this->prophesize(Server::class);
        $server->task(Argument::cetera())->shouldNotBeCalled();

        (new TaskForwardingPipeMessageHandler())->handle($server->reveal(), 1, 'other message');

        $this->addToAssertionCount(1);
    }
}
