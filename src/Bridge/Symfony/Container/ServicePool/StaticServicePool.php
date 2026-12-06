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
     * Always empty: the generated proxies read BaseServicePool::$assignedPool first and fall back to get(),
     * and a cloned proxy holds this pool instead.
     *
     * @internal
     * @var array<int, T>
     */
    // phpcs:ignore SlevomatCodingStandard.Classes.ForbiddenPublicProperty.ForbiddenPublicProperty
    public array $assignedPool;

    /**
     * @param T $instance
     */
    public function __construct(
        private object $instance,
    ) {
        $this->assignedPool = [];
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
