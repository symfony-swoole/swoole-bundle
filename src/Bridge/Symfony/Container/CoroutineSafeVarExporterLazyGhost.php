<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use Closure;
use LogicException;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\VarExporter\Internal\LazyObjectState;
use Throwable;
use WeakMap;

/**
 * A lazy ghost of var-exporter's - what Symfony makes a lazy service of before PHP 8.4 - that no coroutine can
 * see half-built, and which stays lazy until something touches it.
 *
 * var-exporter marks the ghost as being initialized before it calls the initializer, and sets the properties
 * that have a default value. Both are on the object and not on the coroutine: a coroutine touching the ghost
 * while another one is inside the initializer and has yielded reads whatever the constructor has set so far.
 *
 * As {@see CoroutineSafeLazyGhost} does for a native ghost, the initializer makes var-exporter call it again
 * for that coroutine:
 *
 * 1. Its first statement resets the ghost, with var-exporter's own reset: every property unset again, and
 *    the ghost not initialized. Another coroutine touching it now is sent to this initializer, where it waits
 *    for the container mutex - also when it touches the very property the first coroutine did, which PHP
 *    would let it read directly: see {@see LazyObjectMemory::suspendPropertyGuards()}.
 * 2. The coroutine holding the mutex builds the service on an instance of its own.
 * 3. It then moves the properties into the ghost and marks it initialized, with no yield in between. A
 *    coroutine that waited finds it initialized and returns. If the build failed, var-exporter resets the
 *    ghost, as it does without any of this, and the next coroutine tries again.
 *
 * The constructor runs on another instance than the one the container handed out. If it keeps `$this`
 * somewhere, the properties of that instance are made references to the ghost's: what is written to one is
 * read from the other. A readonly property cannot be one, and is copied.
 */
final class CoroutineSafeVarExporterLazyGhost
{
    /**
     * The ghosts that are being built.
     *
     * @var WeakMap<object, true>
     */
    private static WeakMap $beingBuilt;

    /**
     * @param class-string $class a class using var-exporter's LazyGhostTrait
     * @param Closure(object): mixed $initializer runs the constructor, and whatever else builds the service,
     *                                            on the object it is given
     */
    public static function create(string $class, Closure $initializer): object
    {
        LazyObjectMemory::warmUp();

        if (!isset(self::$beingBuilt)) {
            /** @var WeakMap<object, true> $beingBuilt */
            $beingBuilt = new WeakMap();
            self::$beingBuilt = $beingBuilt;
        }

        /** @var object $ghost */
        $ghost = $class::createLazyGhost(static function (object $ghost) use ($initializer): void {
            self::initialize($ghost, $initializer);
        });
        // loaded now: the initializer cannot afford an autoload before its first statements, which can yield
        VarExporterLazyState::of($ghost);

        return $ghost;
    }

    /**
     * @param Closure(object): mixed $initializer
     */
    private static function initialize(object $ghost, Closure $initializer): void
    {
        $state = VarExporterLazyState::of($ghost);
        // nothing may yield before these two
        $state->reset($ghost);
        // This was called from inside one of the ghost's magic methods, for a property PHP does not call
        // that method for again until it returns. A coroutine touching that same property has to get here.
        $guards = LazyObjectMemory::suspendPropertyGuards($ghost);

        try {
            self::build($ghost, $state, $initializer);
        } finally {
            // nothing may yield after this
            LazyObjectMemory::resumePropertyGuards($guards);
        }
    }

    /**
     * @param Closure(object): mixed $initializer
     */
    private static function build(object $ghost, LazyObjectState $state, Closure $initializer): void
    {
        try {
            BlockingContainer::acquireMutex();
        } catch (Throwable $failure) {
            // Once the ghost is built, this call must end without an exception: var-exporter would reset a
            // ghost that another call has already finished.
            if ($state->status === LazyObjectState::STATUS_INITIALIZED_FULL) {
                return;
            }

            throw $failure;
        }

        try {
            if ($state->status === LazyObjectState::STATUS_INITIALIZED_FULL) {
                return;
            }

            $reflector = new ReflectionClass($ghost);

            if (isset(self::$beingBuilt[$ghost])) {
                // Only the coroutine holding the mutex gets here: what it is constructing the service with
                // has touched the service. The ghost has nothing to answer with - the constructor runs on
                // another instance - and building it again from inside its own construction would never end.
                throw new LogicException(sprintf(
                    'The lazy service of class "%s" was used while it was being constructed.',
                    $reflector->getParentClass() ? $reflector->getParentClass()->getName() : $reflector->getName(),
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

            self::handOver($instance, $ghost, $state, $reflector);
        } finally {
            BlockingContainer::releaseMutex();
        }
    }

    /**
     * Nothing in here yields.
     *
     * @param ReflectionClass<object> $reflector
     */
    private static function handOver(
        object $instance,
        object $ghost,
        LazyObjectState $state,
        ReflectionClass $reflector,
    ): void {
        $dynamicProperties = self::dynamicPropertiesOf($instance, $reflector);
        // The ghost keeps its own state, and the instance has none: it is not lazy.
        LazyObjectMemory::moveProperties($instance, $ghost, [VarExporterLazyState::PROPERTY]);
        // Before this call returns and var-exporter does it: a coroutine that comes in while the mutex is
        // given up has to find the ghost initialized, or it would be sent to initialize it again.
        $state->status = LazyObjectState::STATUS_INITIALIZED_FULL;

        foreach ($dynamicProperties as $name => $value) {
            $ghost->{$name} = $value;
        }

        // its properties are the ghost's now, and the ghost's destructor is the one to run
        LazyObjectMemory::skipDestructor($instance);

        // Held by initialize() and by this method only: nothing kept it, and it goes when they return.
        if (LazyObjectMemory::referenceCount($instance) <= 2) {
            return;
        }

        self::shareProperties($ghost, $instance, $reflector);
    }

    /**
     * Makes the declared properties of the instance the constructor ran on, which something kept, references
     * to the ghost's: the same service, with the same state, to whoever holds it.
     *
     * @param ReflectionClass<object> $reflector
     */
    private static function shareProperties(object $ghost, object $instance, ReflectionClass $reflector): void
    {
        for ($class = $reflector; $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if (
                    $property->isStatic()
                    || $property->getDeclaringClass()->getName() !== $class->getName()
                    || $property->getName() === VarExporterLazyState::PROPERTY
                    || !$property->isInitialized($ghost)
                ) {
                    continue;
                }

                self::shareProperty($ghost, $instance, $property);
            }
        }
    }

    private static function shareProperty(object $ghost, object $instance, ReflectionProperty $property): void
    {
        $name = $property->getName();
        // in the scope of the class declaring it: a private property, and a readonly one, are its alone
        $share = match (true) {
            $property->isReadOnly() => static function (object $ghost, object $instance) use ($name): void {
                $instance->{$name} = $ghost->{$name};
            },
            // Without a type the property has to be set before it can be made a reference: the class has a
            // magic getter, which PHP would ask for a reference to a property that is not there.
            !$property->hasType() => static function (object $ghost, object $instance) use ($name): void {
                $instance->{$name} = null;
                // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
                $instance->{$name} = &$ghost->{$name};
            },
            default => static function (object $ghost, object $instance) use ($name): void {
                // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
                $instance->{$name} = &$ghost->{$name};
            },
        };

        Closure::bind($share, null, $property->getDeclaringClass()->getName())($ghost, $instance);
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
