<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost;

use Closure;

/**
 * A service whose constructor keeps `$this` once and nowhere else than in the service: in a closure it holds
 * in a property. That closure is the only thing left holding the instance the constructor ran on.
 */
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal.ClassNeitherAbstractNorFinal
class SelfBoundService
{
    private Closure $greeting;

    public function __construct(private string $name, string $punctuation)
    {
        $this->greeting = fn(): string => 'hello ' . $this->name . $punctuation;
    }

    public function greet(): string
    {
        return ($this->greeting)();
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }
}
