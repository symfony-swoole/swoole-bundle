<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Proxy;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\BaseServicePool;
use SwooleBundle\SwooleBundle\Component\Locking\Channel\ChannelMutex;
use SwooleBundle\SwooleBundle\Tests\Unit\Server\SwooleSpy;

/**
 * A pool that always runs in coroutine 7 and keeps the instance it builds, so a test can ask it what happened.
 *
 * @template-extends BaseServicePool<DestructibleHolder>
 */
final class DestructibleHolderPool extends BaseServicePool
{
    public const int COROUTINE_ID = 7;

    private ?DestructibleHolder $built = null;

    public function __construct()
    {
        parent::__construct(new SwooleSpy(coroutineId: self::COROUTINE_ID), new ChannelMutex(), 10);
    }

    public function built(): ?DestructibleHolder
    {
        return $this->built;
    }

    protected function newServiceInstance(): object
    {
        return $this->built = new DestructibleHolder();
    }
}
