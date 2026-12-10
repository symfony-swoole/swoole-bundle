<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use Closure;
use LogicException;
use ReflectionClass;
use Throwable;
use WeakMap;

/**
 * A native lazy ghost no coroutine can see half-built, which stays lazy until something touches it.
 *
 * PHP marks a ghost initialized before it calls the initializer, on the object and not on the coroutine. A
 * coroutine touching the ghost while another one is inside the initializer and has yielded therefore reads
 * whatever the constructor has set so far, and runs no code of the bundle's on the way.
 *
 * So the initializer makes PHP call it again for that coroutine:
 *
 * 1. Its first statement puts the ghost back into the state newLazyGhost() made, uninitialized and with
 *    every property lazy. Another coroutine touching it now makes PHP initialize it again, which is an
 *    ordinary call of this initializer: it waits for the container mutex, and an exception in it is thrown
 *    where the ghost was touched.
 * 2. The coroutine holding the mutex builds the service on an instance of its own, where the constructor
 *    runs as it does anywhere else.
 * 3. It then moves the properties into the ghost and marks it initialized, with no yield in between. A
 *    coroutine that waited finds it built and returns. If the build failed, PHP reverts the ghost to lazy,
 *    as it does without any of this, and the next coroutine tries again.
 *
 * Afterwards the ghost is a plain object: nothing is left on it and no access costs anything.
 *
 * What differs from a ghost of PHP's own: the constructor runs on another instance than the one the
 * container handed out. If it keeps `$this` somewhere - in a closure, in a registry - that instance becomes
 * a lazy proxy of the ghost, so both are the same service with the same state, but not the same object.
 *
 * Several initializations of one ghost in progress at once is not something PHP expects. It holds because of
 * how zend_lazy_object_init() is written, see {@see LazyObjectMemory}, and in a build of PHP without
 * assertions: one of them asserts that the ghost's initializer is still registered when it is done.
 */
final class CoroutineSafeLazyGhost
{
    /**
     * The ghosts that are built, for the coroutines that waited while they were.
     *
     * @var WeakMap<object, true>
     */
    private static WeakMap $built;

    /**
     * The ghosts that are being built.
     *
     * @var WeakMap<object, true>
     */
    private static WeakMap $beingBuilt;

    /**
     * @param class-string $class
     * @param Closure(object): mixed $initializer runs the constructor, and whatever else builds the service,
     *                                            on the object it is given
     */
    public static function create(string $class, Closure $initializer): object
    {
        LazyObjectMemory::warmUp();

        if (!isset(self::$built)) {
            /** @var WeakMap<object, true> $built */
            $built = new WeakMap();
            self::$built = $built;
            /** @var WeakMap<object, true> $beingBuilt */
            $beingBuilt = new WeakMap();
            self::$beingBuilt = $beingBuilt;
        }

        $reflector = new ReflectionClass($class);

        return $reflector->newLazyGhost(static function (object $ghost) use ($reflector, $initializer): void {
            self::initialize($ghost, $reflector, $initializer);
        });
    }

    /**
     * @param ReflectionClass<object> $reflector
     * @param Closure(object): mixed $initializer
     */
    private static function initialize(object $ghost, ReflectionClass $reflector, Closure $initializer): void
    {
        // nothing may yield before this
        LazyObjectMemory::makeGhostPristine($ghost);

        try {
            BlockingContainer::acquireMutex();
        } catch (Throwable $failure) {
            // Once the ghost is built, this call must end without an exception: PHP would revert a ghost
            // that another call has already finished.
            if (isset(self::$built[$ghost])) {
                return;
            }

            throw $failure;
        }

        try {
            if (isset(self::$built[$ghost])) {
                return;
            }

            if (isset(self::$beingBuilt[$ghost])) {
                // Only the coroutine holding the mutex gets here: what it is constructing the service with
                // has touched the service. The ghost has nothing to answer with - the constructor runs on
                // another instance - and building it again from inside its own construction would never end.
                throw new LogicException(sprintf(
                    'The lazy service of class "%s" was used while it was being constructed.',
                    $reflector->getName(),
                ));
            }

            $instance = $reflector->newInstanceWithoutConstructor();
            self::$beingBuilt[$ghost] = true;

            try {
                $initializer($instance);
            } catch (Throwable $failure) {
                // as for any object whose constructor threw
                LazyObjectMemory::skipDestructor($instance);

                throw $failure;
            } finally {
                unset(self::$beingBuilt[$ghost]);
            }

            self::handOver($instance, $ghost, $reflector);
        } finally {
            BlockingContainer::releaseMutex();
        }
    }

    /**
     * Nothing in here yields.
     *
     * @param ReflectionClass<object> $reflector
     */
    private static function handOver(object $instance, object $ghost, ReflectionClass $reflector): void
    {
        $dynamicProperties = self::dynamicPropertiesOf($instance, $reflector);
        LazyObjectMemory::moveProperties($instance, $ghost);
        LazyObjectMemory::markGhostInitialized($ghost);
        self::$built[$ghost] = true;

        foreach ($dynamicProperties as $name => $value) {
            $ghost->{$name} = $value;
        }

        // its properties are the ghost's now, and the ghost's destructor is the one to run
        LazyObjectMemory::skipDestructor($instance);

        // Held by initialize() and by this method only: nothing kept it, and it goes when they return.
        if (LazyObjectMemory::referenceCount($instance) <= 2) {
            return;
        }

        // Something kept the instance the constructor ran on. It becomes a proxy of the ghost, so that it is
        // the same service, with the same state, to whoever holds it.
        $reflector->resetAsLazyProxy(
            $instance,
            static fn(): object => $ghost,
            ReflectionClass::SKIP_DESTRUCTOR,
        );
        $reflector->initializeLazyObject($instance);
    }

    /**
     * @param ReflectionClass<object> $reflector
     * @return array<string, mixed>
     */
    private static function dynamicPropertiesOf(object $instance, ReflectionClass $reflector): array
    {
        $dynamicProperties = [];

        foreach (get_mangled_object_vars($instance) as $name => $value) {
            $name = (string) $name;

            // a private or protected one is declared, and so is a public one the class knows
            if (str_starts_with($name, "\0") || $reflector->hasProperty($name)) {
                continue;
            }

            $dynamicProperties[$name] = $value;
        }

        return $dynamicProperties;
    }
}
