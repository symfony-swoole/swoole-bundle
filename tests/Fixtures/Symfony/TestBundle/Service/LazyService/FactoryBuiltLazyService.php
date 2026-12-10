<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyService;

/**
 * A lazy service built by a factory, {@see SlowLazyServiceFactory}.
 *
 * Symfony hands such a service out as a lazy proxy instead of a ghost: an empty object that forwards to
 * whatever the factory returns, once something touches it and the factory has been called.
 */
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal.ClassNeitherAbstractNorFinal
class FactoryBuiltLazyService
{
    public const string GREETING = 'Hello from the service a factory built lazily.';

    private static int $instances = 0;

    private readonly int $instance;

    public function __construct(private readonly string $greeting)
    {
        ++self::$instances;
        $this->instance = self::$instances;
    }

    /**
     * The greeting, and which instance of this class in the worker answers: the factory has to be called
     * once, however many coroutines touch the proxy before it has returned.
     */
    public function greet(): string
    {
        return sprintf('%s (instance %d)', $this->greeting, $this->instance);
    }
}
