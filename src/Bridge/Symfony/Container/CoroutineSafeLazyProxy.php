<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use Assert\Assertion;
use Closure;
use LogicException;
use ReflectionClass;
use Throwable;
use WeakMap;

/**
 * A native lazy proxy whose factory runs once however many coroutines touch the proxy at the same time, and
 * which no coroutine can see without its instance. It stays lazy until something touches it.
 *
 * It is what a lazy service built by a factory is made of: the proxy forwards to whatever instance the
 * factory returns. PHP marks the proxy initialized before it calls the factory, on the object and not on the
 * coroutine, so a coroutine touching the proxy while another one is inside the factory and has yielded
 * reads the proxy's own properties, which are never set.
 *
 * As {@see CoroutineSafeLazyGhost} does, the factory makes PHP call it again for that coroutine:
 *
 * 1. Its first statement puts the proxy back into the state newLazyProxy() made. Another coroutine touching
 *    it now makes PHP initialize it again, which is an ordinary call of this factory: it waits for the
 *    container mutex, and an exception in it is thrown where the proxy was touched.
 * 2. The coroutine holding the mutex calls the service's factory, and keeps the instance.
 * 3. Every call returns that one instance to PHP, with no yield between leaving the proxy as PHP expects it
 *    and returning. PHP is not written for a second call to return for the same proxy, so before it does,
 *    what PHP kept of the first is arranged so that it comes out right: see
 *    {@see LazyObjectMemory::prepareProxyToBeInitialized()}.
 *
 * Afterwards it is an initialized proxy like any other of PHP's.
 */
final class CoroutineSafeLazyProxy
{
    /**
     * What each proxy forwards to, for the coroutines that waited while it was built.
     *
     * @var WeakMap<object, object>
     */
    private static WeakMap $instances;

    /**
     * The proxies whose factory is running.
     *
     * @var WeakMap<object, true>
     */
    private static WeakMap $beingBuilt;

    /**
     * @param class-string $class
     * @param Closure(object): mixed $factory returns the instance the proxy forwards to
     */
    public static function create(string $class, Closure $factory): object
    {
        LazyObjectMemory::warmUp();

        if (!isset(self::$instances)) {
            /** @var WeakMap<object, object> $instances */
            $instances = new WeakMap();
            self::$instances = $instances;
            /** @var WeakMap<object, true> $beingBuilt */
            $beingBuilt = new WeakMap();
            self::$beingBuilt = $beingBuilt;
        }

        $reflector = new ReflectionClass($class);

        return $reflector->newLazyProxy(
            static fn(object $proxy): mixed => self::initialize($proxy, $reflector, $factory),
        );
    }

    /**
     * @param ReflectionClass<object> $reflector
     * @param Closure(object): mixed $factory
     */
    private static function initialize(object $proxy, ReflectionClass $reflector, Closure $factory): mixed
    {
        // nothing may yield before this
        LazyObjectMemory::makeProxyPristine($proxy);
        $failure = null;

        try {
            BlockingContainer::acquireMutex();

            try {
                if (!isset(self::$instances[$proxy])) {
                    self::$instances[$proxy] = self::build($proxy, $reflector, $factory);
                }
            } finally {
                // can yield, to a coroutine waiting for the mutex
                BlockingContainer::releaseMutex();
            }
        } catch (Throwable $failure) {
            // thrown below, unless there is an instance: once another call has returned it to PHP, this one
            // must return it as well - PHP would make an initialized proxy uninitialized again
        }

        // nothing may yield from here on
        $instance = self::$instances[$proxy] ?? null;

        if ($instance === null) {
            // PHP leaves the proxy lazy, as it does without any of this, and the next coroutine tries again
            throw $failure ?? new LogicException('A lazy proxy was left without an instance.');
        }

        LazyObjectMemory::prepareProxyToBeInitialized($proxy);

        return $instance;
    }

    /**
     * @param ReflectionClass<object> $reflector
     * @param Closure(object): mixed $factory
     */
    private static function build(object $proxy, ReflectionClass $reflector, Closure $factory): object
    {
        if (isset(self::$beingBuilt[$proxy])) {
            // Only the coroutine holding the mutex gets here. PHP would hand it the proxy's own properties,
            // which are never set; calling the factory again from inside itself would never end.
            throw new LogicException(sprintf(
                'The lazy service of class "%s" was used while its factory was building it.',
                $reflector->getName(),
            ));
        }

        self::$beingBuilt[$proxy] = true;

        try {
            $instance = $factory($proxy);
        } finally {
            unset(self::$beingBuilt[$proxy]);
        }

        // PHP's own check of what a factory may return, and its own errors, on a proxy made for it. An
        // instance PHP refused must not be kept: every coroutine would be handed it again.
        $probe = $reflector->newLazyProxy(static fn(): mixed => $instance);
        $reflector->initializeLazyObject($probe);
        Assertion::isObject($instance);

        return $instance;
    }
}
