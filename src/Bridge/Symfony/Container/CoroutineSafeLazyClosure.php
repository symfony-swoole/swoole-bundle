<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use Assert\Assertion;
use Closure;
use Override;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Argument\LazyClosure;

/**
 * Symfony's LazyClosure, made safe for coroutines that call it while the service behind it is being built.
 *
 * Symfony generates every lazy closure - an adapter for a single-method interface, or a closure with
 * `lazy: true` - as an anonymous subclass of LazyClosure whose method calls `$this->service->method()`.
 * LazyClosure unsets that readonly property in its constructor, so the first read reaches __get(), which
 * runs the initializer and then sets the property.
 *
 * PHP stops __get() from recursing with a guard it keeps on the object, not on the coroutine. While one
 * coroutine is inside __get() and has yielded in the initializer - waiting for the container mutex, or in a
 * constructor doing I/O - any other coroutine reading `$this->service` finds the guard set, skips __get()
 * and reads the uninitialized property itself: "Typed property LazyClosure::$service must not be accessed
 * before initialization". And had it reached __get(), it would have set the readonly property a second time.
 *
 * The container builder rewrites the generated anonymous classes to extend this class and to call
 * coroutineSafeService() instead of reading the property. A method has no such guard: a coroutine that
 * comes in while another is building the service runs the initializer too, which hands it the same shared
 * service, built once under the container mutex. Only the first result is kept, so a non-shared service
 * stays one instance per closure, as in Symfony.
 *
 * @see \SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder\LazyClosureCodeRewriter
 */
abstract class CoroutineSafeLazyClosure extends LazyClosure
{
    private ?object $resolvedService = null;

    public function __construct(private readonly Closure $serviceInitializer)
    {
        parent::__construct($serviceInitializer);
    }

    /**
     * Reading `service` from outside goes through the same path as the generated method, so that the
     * property and the method can never hold two different instances.
     */
    #[Override]
    public function __get(mixed $name): mixed
    {
        if ($name !== 'service') {
            return parent::__get($name);
        }

        return $this->coroutineSafeService();
    }

    /**
     * Final, so that an interface method of the same name fails loudly when the class is declared instead
     * of recursing into itself.
     */
    final protected function coroutineSafeService(): object
    {
        if ($this->resolvedService !== null) {
            return $this->resolvedService;
        }

        $service = ($this->serviceInitializer)();

        if (is_string($service)) {
            Assertion::classExists($service);
            $service = (new ReflectionClass($service))->newInstanceWithoutConstructor();
        }

        Assertion::isObject($service);

        // another coroutine may have finished first while this one was yielding in the initializer
        return $this->resolvedService ??= $service;
    }
}
