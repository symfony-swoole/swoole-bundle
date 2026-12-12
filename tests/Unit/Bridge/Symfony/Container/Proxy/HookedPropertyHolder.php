<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

/**
 * A virtual hooked property over a private array - the shape of Symfony 8.2's `AbstractKernel::$bundleClasses`.
 * Not final, because removing `final` from a proxied class is z-engine's job, and z-engine is not loaded in unit
 * tests. phpcs.xml leaves the file out: PHP_CodeSniffer does not parse property hooks yet.
 */
class HookedPropertyHolder
{
    /**
     * @var list<string>
     */
    protected array $items {
        get => $this->store;
        set(array $items) {
            $this->store = $items;
        }
    }

    /**
     * @var list<string>
     */
    private array $store = [];

    /**
     * @param list<string> $items
     */
    public function __construct(array $items)
    {
        $this->items = $items;
    }

    /**
     * @return list<string>
     */
    public function items(): array
    {
        return $this->items;
    }
}
