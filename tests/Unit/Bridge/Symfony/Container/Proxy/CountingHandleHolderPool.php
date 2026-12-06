<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\BaseServicePool;
use SwooleBundle\SwooleBundle\Component\Locking\Channel\ChannelMutex;
use SwooleBundle\SwooleBundle\Tests\Unit\Server\SwooleSpy;

/**
 * A pool that always runs in coroutine 7 and counts the instances it builds.
 *
 * @template-extends BaseServicePool<MutableHandleHolder>
 */
final class CountingHandleHolderPool extends BaseServicePool
{
    public const int COROUTINE_ID = 7;

    private int $built = 0;

    public function __construct()
    {
        parent::__construct(new SwooleSpy(coroutineId: self::COROUTINE_ID), new ChannelMutex(), 10);
    }

    public function built(): int
    {
        return $this->built;
    }

    protected function newServiceInstance(): object
    {
        $this->built++;

        return new MutableHandleHolder();
    }
}
