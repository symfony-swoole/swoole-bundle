<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\Exception;

use Symfony\Component\Messenger\Exception\TransportException;

final class CannotSendFromTaskWorkerException extends TransportException
{
    public static function make(): self
    {
        return new self(
            'Cannot dispatch a Messenger message from a Swoole task worker: '
            . 'Server->task() is only allowed in an event worker. '
            . 'Route the message to another transport (sync:// or a queue transport), '
            . 'or handle it synchronously instead of sending it over the swoole-task transport.'
        );
    }
}
