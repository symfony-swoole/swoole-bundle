<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\EventListener;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\EventListener\DebugHandlersListener;

/**
 * Symfony's DebugHandlersListener, minus kernel.request, for coroutine mode.
 *
 * On every main request Symfony's listener points the global exception handler at the kernel's
 * terminateWithException() for that request. In a Swoole worker no exception reaches the global handler from a
 * request - the kernel and the bundle's request handler catch them all - so this only spent time per request,
 * and the request it captured made the listener per-request state that had to be pooled under coroutines. The
 * console.command subscription stays: it is what sets the handler for swoole:server:run itself.
 */
final readonly class ConsoleOnlyDebugHandlersListener implements EventSubscriberInterface
{
    public function __construct(
        private DebugHandlersListener $listener,
    ) {}

    /**
     * @return array<string, array{string, int}>
     */
    public static function getSubscribedEvents(): array
    {
        if (!defined(ConsoleEvents::class . '::COMMAND')) {
            return [];
        }

        return [ConsoleEvents::COMMAND => ['configure', 2048]];
    }

    public function configure(?object $event = null): void
    {
        $this->listener->configure($event);
    }
}
