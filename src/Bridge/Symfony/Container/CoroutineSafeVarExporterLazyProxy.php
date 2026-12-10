<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use Closure;
use Symfony\Component\VarExporter\Internal\LazyObjectState;
use WeakReference;

/**
 * A lazy proxy of var-exporter's - an object of a class Symfony generated, which forwards to what its
 * initializer returns - whose initializer runs once however many coroutines touch the proxy at the same time.
 *
 * It is what Symfony makes a lazy service built by a factory of before PHP 8.4, and on every version a lazy
 * service that is proxied by its interfaces. The generated class calls the initializer wherever it finds no
 * instance, and stores what it returns:
 *
 *     $this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)()
 *
 * A second coroutine coming there while the first is inside the initializer and has yielded finds no instance
 * either, and calls it too: the service is built twice, and the coroutines go on with one instance each. Where
 * the instance is asked for through a magic getter, it fails instead: PHP does not call the getter a second
 * time while it runs, and the coroutine reads a property that is not set.
 *
 * The initializer given to the proxy here waits for the container mutex, and returns the instance another
 * coroutine has stored meanwhile. It stores the instance itself as well, before it gives the mutex up, and
 * does not leave that to its caller: giving the mutex up can let a waiting coroutine in first.
 *
 * It does not remember the instance on its own, so a proxy that is reset - var-exporter drops the instance -
 * is built anew on its next use, as it is without any of this.
 */
final class CoroutineSafeVarExporterLazyProxy
{
    /**
     * @var WeakReference<LazyObjectState>|null
     */
    private ?WeakReference $state = null;

    /**
     * @var WeakReference<object>|null
     */
    private ?WeakReference $proxy = null;

    /**
     * @param Closure(): object $initializer
     */
    private function __construct(private readonly Closure $initializer) {}

    /**
     * @param class-string $class a class using one of var-exporter's lazy proxy traits
     * @param Closure(): object $initializer returns the instance the proxy forwards to
     */
    public static function create(string $class, Closure $initializer): object
    {
        LazyObjectMemory::warmUp();
        $guard = new self($initializer);
        /** @var object $proxy */
        $proxy = $class::createLazyProxy($guard->initialize(...));
        // weakly: the proxy holds the state, which holds the initializer, which holds this
        $guard->state = WeakReference::create(VarExporterLazyState::of($proxy));
        $guard->proxy = WeakReference::create($proxy);

        return $proxy;
    }

    private function initialize(): object
    {
        // This is called from inside a magic getter - the proxy's, when a property of it is read, or the
        // state's, which is how the generated methods of a proxy by interface get the instance. PHP does not
        // call a getter again for the property it is running for, until it returns. A coroutine reading that
        // same property has to get here. Nothing may yield before this.
        $guards = [];

        foreach ([$this->proxy?->get(), $this->state?->get()] as $guarded) {
            if ($guarded === null) {
                continue;
            }

            $guards = [...$guards, ...LazyObjectMemory::suspendPropertyGuards($guarded)];
        }

        try {
            return $this->build();
        } finally {
            // nothing may yield after this
            LazyObjectMemory::resumePropertyGuards($guards);
        }
    }

    private function build(): object
    {
        BlockingContainer::acquireMutex();

        try {
            $state = $this->state?->get();

            if ($state !== null && isset($state->realInstance)) {
                // built by another coroutine while this one waited for the mutex
                return $state->realInstance;
            }

            $instance = ($this->initializer)();

            if ($state !== null) {
                $state->realInstance = $instance;
            }

            return $instance;
        } finally {
            BlockingContainer::releaseMutex();
        }
    }
}
