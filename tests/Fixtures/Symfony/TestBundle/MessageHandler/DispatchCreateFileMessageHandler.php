<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\MessageHandler;

use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Message\CreateFileMessage;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Message\DispatchCreateFileMessage;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class DispatchCreateFileMessageHandler
{
    public function __construct(private MessageBusInterface $bus) {}

    public function __invoke(DispatchCreateFileMessage $message): void
    {
        $this->bus->dispatch(new CreateFileMessage($message->fileName(), $message->content()));
    }
}
