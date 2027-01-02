<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\Exception;

use Symfony\Component\Messenger\Exception\TransportException;

final class TaskForwardingFailedException extends TransportException
{
    public static function toWorker(int $workerId): self
    {
        return new self(sprintf(
            'Could not forward message from a Swoole task worker to the event worker with id %d.',
            $workerId
        ));
    }
}
