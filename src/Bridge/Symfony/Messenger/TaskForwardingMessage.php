<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger;

use Symfony\Component\Messenger\Envelope;

/**
 * Wraps an envelope sent from a task worker, so it can be recognized in an event worker
 * and dispatched as a task from there (Swoole allows to create tasks only in event workers).
 */
final readonly class TaskForwardingMessage
{
    public function __construct(public Envelope $envelope) {}
}
