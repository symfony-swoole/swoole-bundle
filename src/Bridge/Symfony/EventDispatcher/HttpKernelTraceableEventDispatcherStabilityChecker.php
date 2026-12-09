<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\StabilityChecker;
use Symfony\Component\HttpKernel\Debug\TraceableEventDispatcher;
use UnexpectedValueException;

/**
 * Drops the application's debug event dispatcher once an event's listener sorting was
 * interrupted - see InterruptedListenerSorting.
 *
 * Reported to the error log rather than through the application's logger, for the reason
 * ServicePoolContainer::report() gives: a stability check runs inside the pool's release loop, where the
 * pooled logger may already have been handed back.
 */
final readonly class HttpKernelTraceableEventDispatcherStabilityChecker implements StabilityChecker
{
    public function isStable(object $service): bool
    {
        if (!$service instanceof TraceableEventDispatcher) {
            throw new UnexpectedValueException(
                sprintf('Invalid service - expected %s, got %s', TraceableEventDispatcher::class, $service::class)
            );
        }

        return InterruptedListenerSorting::isStable($service);
    }

    public static function getSupportedClass(): string
    {
        return TraceableEventDispatcher::class;
    }
}
