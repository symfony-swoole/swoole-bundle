<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use ReflectionClass;
use Symfony\Component\VarExporter\LazyObjectInterface;

/**
 * The lazy objects Symfony makes lazy services of, whichever kind the container generated: PHP 8.4's
 * native ghosts and proxies, or the var-exporter ones before them.
 *
 * Under coroutines a lazy service is initialized as soon as the container has made it, while the container
 * mutex is still held, because a lazy object cannot be initialized safely later. PHP marks a native lazy
 * object initialized before it runs the initializer, and the var-exporter ones keep their state on the
 * object too - in both cases on the object, not on the coroutine. A coroutine touching the object while
 * another one is inside the initializer and has yielded finds it initialized, with the properties the
 * constructor has not set yet: "Typed property ... must not be accessed before initialization", or the
 * default value of a property without a type.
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
