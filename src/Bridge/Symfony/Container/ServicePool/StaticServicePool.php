<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool;

/**
 * @template T of object
 * @template-implements ServicePool<T>
 */
final readonly class StaticServicePool implements ServicePool
{
    /**
     * Always empty: the generated proxies read their instance off it first and fall back to get(),
     * and a cloned proxy holds this pool instead.
     *
     * @var AssignedInstances<T>
     */
    private AssignedInstances $none;

    /**
     * @param T $instance
     */
    public function __construct(
        private object $instance,
    ) {
        /** @var AssignedInstances<T> $none */
        $none = new AssignedInstances();
        $this->none = $none;
    }

    /**
     * @return T
     */
    public function get(): object
    {
        return $this->instance;
    }

    /**
     * @return T
     */
    public function getAssigned(): object
    {
        return $this->instance;
    }

    /**
     * @return AssignedInstances<T>
     */
    public function assignedInstances(): AssignedInstances
    {
        return $this->none;
    }

    public function releaseFromCoroutine(): void
    {
        // no need to release anything
    }

    public function discardUnstableAssigned(): void
    {
        // the one instance is the pool - there is nothing to replace it with
    }

    public function drain(): void
    {
        // the one instance is the container's own service, and goes with the container
    }
}
