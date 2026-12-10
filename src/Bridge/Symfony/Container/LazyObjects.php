<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use ReflectionClass;
use Symfony\Component\VarExporter\LazyObjectInterface;

/**
 * The lazy objects Symfony makes lazy services of, whichever kind the container generated: PHP 8.4's
 * native ghosts and proxies, or the var-exporter ones.
 *
 * A lazy object is not safe to initialize under coroutines as PHP and var-exporter make it. Both mark the
 * object as initialized before they run the initializer, on the object and not on the coroutine. A coroutine
 * touching the object while another one is inside the initializer and has yielded finds it initialized, with
 * the properties the constructor has not set yet: "Typed property ... must not be accessed before
 * initialization", or the default value of a property without a type.
 *
 * The container builder replaces the lazy objects in the generated container with the bundle's own, which
 * are safe - {@see CoroutineSafeLazyGhost}, {@see CoroutineSafeLazyProxy} and their var-exporter
 * counterparts. A lazy object it finds no replacement for is initialized with this class as soon as the
 * container has made it, while the container mutex is still held.
 *
 * @see \SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder\Symfony63PlusBuilder
 */
final class LazyObjects
{
    public static function isUninitialized(object $object): bool
    {
        if ($object instanceof LazyObjectInterface) {
            return !$object->isLazyObjectInitialized();
        }

        return PHP_VERSION_ID >= 80400 && (new ReflectionClass($object))->isUninitializedLazyObject($object);
    }

    public static function initialize(object $object): void
    {
        if ($object instanceof LazyObjectInterface) {
            $object->initializeLazyObject();

            return;
        }

        (new ReflectionClass($object))->initializeLazyObject($object);
    }
}
