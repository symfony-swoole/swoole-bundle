<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost;

use Closure;

/**
 * {@see SelfBoundService}, readonly: nothing can be written to the instance its closure is bound to later.
 */
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal.ClassNeitherAbstractNorFinal
readonly class ReadonlySelfBoundService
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
}
