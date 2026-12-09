<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use Override;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Component\Locking\Channel\ChannelMutexFactory;
use SwooleBundle\SwooleBundle\Component\Locking\RecursiveOwner\RecursiveOwnerMutex;
use SwooleBundle\SwooleBundle\Component\Locking\RecursiveOwner\RecursiveOwnerMutexFactory;
use Symfony\Component\DependencyInjection\Container;

abstract class BlockingContainer extends Container
{
    protected static RecursiveOwnerMutex $mutex;

    protected static bool $isMutexInitialized = false;

    protected static string $buildContainerNs = '';

    /**
     * Lazy services being initialized by the generated factories, by factory, while they are out of the
     * container. Only the coroutine holding the mutex reads or writes it.
     *
     * @var array<string, object>
     */
    protected array $lazyServicesBeingInitialized = [];

    /**
     * How many get() calls are between taking the mutex and letting it go, in any coroutine. The same as
     * self::$mutex->isAcquired() for this mutex, which only this class takes, without the call.
     */
    private static int $holders = 0;

    #[Override]
    public function get(string $id, int $invalidBehavior = self::EXCEPTION_ON_INVALID_REFERENCE): ?object
    {
        // Services are only built while the mutex is held, so when nobody holds it, one already in
        // $services is complete and can be handed out without taking the mutex.
        if (self::$holders === 0 && isset($this->services[$id])) {
            return $this->services[$id];
        }

        self::$mutex->acquire();
        ++self::$holders;

        try {
            $service = parent::get($id, $invalidBehavior);
        } finally {
            --self::$holders;
            self::$mutex->release();
        }

        return $service;
    }

    /**
     * The mutex services are built under, for what builds one outside the generated factories: a lazy service
     * constructed on first use. The same mutex and not one of its own, because building a service takes this
     * one as well, and two mutexes taken in either order can deadlock.
     */
    public static function acquireMutex(): void
    {
        self::$mutex->acquire();
    }

    public static function releaseMutex(): void
    {
        self::$mutex->release();
    }

    public static function setBuildContainerNs(string $buildContainerNs): void
    {
        self::$buildContainerNs = $buildContainerNs;
    }

    public static function initializeMutex(Swoole $swoole): void
    {
        if (self::$isMutexInitialized) {
            return;
        }

        self::$mutex = (new RecursiveOwnerMutexFactory($swoole, new ChannelMutexFactory()))->newMutex();
        self::$isMutexInitialized = true;
    }
}
