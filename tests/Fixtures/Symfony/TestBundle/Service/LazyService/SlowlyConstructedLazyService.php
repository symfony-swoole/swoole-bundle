<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyService;

use Symfony\Component\DependencyInjection\Attribute\Lazy;

/**
 * A lazy service whose constructor yields.
 *
 * Symfony hands out a lazy service as an empty object and runs the constructor when something first
 * touches it. Under the coroutine hooks usleep() suspends only the coroutine running that constructor, and
 * the other coroutines go on - which is when one of them touches the same object. In an application the
 * yield comes from the container mutex or from I/O in a constructor; here it is made certain.
 *
 * The property is typed and set in the constructor, so a coroutine reading it before the constructor has
 * finished fails loudly instead of reading a default.
 */
#[Lazy]
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal.ClassNeitherAbstractNorFinal
class SlowlyConstructedLazyService
{
    public const string GREETING = 'Hello from the lazily constructed service.';

    private const int CONSTRUCTION_MICROSECONDS = 300_000;

    private readonly string $greeting;

    public function __construct()
    {
        usleep(self::CONSTRUCTION_MICROSECONDS);
        $this->greeting = self::GREETING;
    }

    public function greet(): string
    {
        return $this->greeting;
    }
}
