<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\Exception\TaskForwardingFailedException;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

final readonly class SwooleServerTaskSender implements SenderInterface
{
    public function __construct(private HttpServer $httpServer) {}

    public function send(Envelope $envelope): Envelope
    {
        /** @var SentStamp|null $sentStamp */
        $sentStamp = $envelope->last(SentStamp::class);
        $alias = $sentStamp === null ? 'swoole-task' : $sentStamp->getSenderAlias() ?? $sentStamp->getSenderClass();

        $envelope = $envelope->with(new ReceivedStamp($alias));

        if ($this->httpServer->isTaskWorker()) {
            // Swoole allows to create tasks only in event workers, so the envelope has to be forwarded to one
            $workerId = $this->httpServer->getRandomEventWorkerId();

            if (!$this->httpServer->sendMessageToWorker(new TaskForwardingMessage($envelope), $workerId)) {
                throw TaskForwardingFailedException::toWorker($workerId);
            }

            return $envelope;
        }

        $this->httpServer->dispatchTask($envelope);

        return $envelope;
    }
}
