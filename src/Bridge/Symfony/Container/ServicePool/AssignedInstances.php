<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool;

/**
 * The instances a pool has assigned, by the coroutine they are assigned to.
 *
 * The pool keeps it private and is the only one to write it; it hands the same object to the proxies generated for
 * it, which look their instance up here on every method call and ask the pool only when the coroutine has none yet.
 * Reading a property of an object costs no more than reading one of the pool, where a getter would add a method call
 * to every proxied call - and the pool itself has no public property for anybody to write.
 *
 * @internal
 * @template T of object
 */
final class AssignedInstances
{
    /**
     * @var array<int, T>
     */
    // phpcs:ignore SlevomatCodingStandard.Classes.ForbiddenPublicProperty.ForbiddenPublicProperty
    public array $byCoroutine = [];
}
