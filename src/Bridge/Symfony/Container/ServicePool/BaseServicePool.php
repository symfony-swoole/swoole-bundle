<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool;

use Swoole\Coroutine\Channel;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Disposer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Initializer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\StabilityChecker;
use SwooleBundle\SwooleBundle\Common\Adapter\CoroutineYielding;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Component\Locking\Mutex;

/**
 * Every coroutine that asks for the service gets an instance of its own, up to $instancesLimit at a time, and gives
 * it back when it ends; an instance given back waits in the free pool for the next coroutine.
 *
 * The free pool keeps as many instances as were ever in use at once, unless $idleLimit says otherwise: a burst of
 * concurrent requests leaves that many instances behind for the life of the worker, and where an instance holds a
 * server's session - a database connection - each one is a session the server keeps open for nothing. With an idle
 * limit, an instance given back to a free pool that already holds that many is dropped instead, and handed to the
 * $disposer, which lets go of what it holds.
 *
 * An instance is given back as its coroutine ends, from a deferred callback, but that coroutine has not ended yet: it
 * goes on giving back its other instances, and any of that may wait on I/O - a connection's ping, on its way back.
 * Meanwhile the instance can be taken by another coroutine - one waiting at the limit is woken by the very release,
 * and both runtimes switch to it there and then. Two coroutines that are both still running then use one instance: the
 * next one writes what the one before it, not yet ended, wrote last - an entity manager's
 * HydrationCompleteHandler::$deferredPostLoadInvocations, for one.
 *
 * So a coroutine takes from the free pool an instance whose coroutine has ended, and when every free one is still
 * with a coroutine on its way out, waits for that coroutine to be gone. The wait is in the coroutine taking it, which
 * already exists: giving back later instead, from a coroutine or a timer started once the other has ended, is what a
 * runtime limiting how many coroutines run at once (OpenSwoole's max_concurrency) queues behind the coroutines waiting
 * for that very instance - and none of them ever runs again.
 *
 * @template T of object
 * @template-implements ServicePool<T>
 */
abstract class BaseServicePool implements ServicePool
{
    /**
     * How many times a coroutine waiting for one on its way out lets the others run before it falls back to checking
     * on a timer. The one on its way out has nothing left to do but give back the rest of its instances, so the first
     * round is usually enough; one that waits on I/O to do it - a connection's ping - is not worth spinning for.
     */
    private const int ENDING_COROUTINE_YIELDS = 10;

    /**
     * How often a coroutine waiting for one on its way out checks whether it is gone once it has stopped yielding,
     * or where the runtime cannot yield without a timer. A timer costs some 15 microseconds of CPU a time, and the
     * runtimes round it up to some 2 milliseconds, where a yield costs a few microseconds at most.
     */
    private const float ENDING_COROUTINE_CHECK_SECONDS = 0.001;

    /**
     * Instances by the coroutine they are assigned to, shared with the generated proxies, which read them
     * without calling get() on every proxied method but a coroutine's first. Only this class writes it.
     *
     * @var AssignedInstances<T>
     */
    private readonly AssignedInstances $assigned;

    /**
     * Pools that assigned an instance, by coroutine: the container's release cycle visits only these
     * instead of every pool. Keyed by spl_object_id() of the pool, which lives as long as the container.
     *
     * @var array<int, array<int, true>>
     */
    private static array $touchedByCoroutine = [];

    private int $assignedCount = 0;

    /**
     * spl_object_id() of this pool, the key it has in $touchedByCoroutine.
     */
    private readonly int $poolId;

    /**
     * The free instances, last given back last: a coroutine takes the one on top, the one most recently used.
     *
     * @var array<int, T>
     */
    private array $freePool = [];

    /**
     * The coroutine each instance in the free pool was given back by, at the same position as the instance.
     *
     * @var array<int, int>
     */
    private array $givenBackBy = [];

    public function __construct(
        private readonly Swoole $swoole,
        private readonly Mutex $mutex,
        private readonly int $instancesLimit = 50,
        private readonly ?StabilityChecker $stabilityChecker = null,
        private readonly ?Initializer $initializer = null,
        private readonly ?int $idleLimit = null,
        private readonly ?Disposer $disposer = null,
    ) {
        /** @var AssignedInstances<T> $assigned */
        $assigned = new AssignedInstances();
        $this->assigned = $assigned;
        $this->poolId = spl_object_id($this);
    }

    /**
     * @return T
     */
    public function get(): object
    {
        $cId = $this->swoole->getCoroutineId();

        if (isset($this->assigned->byCoroutine[$cId])) {
            return $this->assigned->byCoroutine[$cId];
        }

        if ($this->assignedCount >= $this->instancesLimit) {
            // this will wait until a different coroutine will release the lock
            $this->lockPool();
        }

        $this->assignedCount++;
        self::$touchedByCoroutine[$cId][$this->poolId] = true;

        return $this->assigned->byCoroutine[$cId] = $this->getServiceToAssign($cId);
    }

    /**
     * @return AssignedInstances<T>
     */
    public function assignedInstances(): AssignedInstances
    {
        return $this->assigned;
    }

    /**
     * @return array<int, true> spl_object_id() of the pools that assigned to the coroutine
     */
    public static function touchedIn(int $cId): array
    {
        return self::$touchedByCoroutine[$cId] ?? [];
    }

    public static function forgetTouchedIn(int $cId): void
    {
        unset(self::$touchedByCoroutine[$cId]);
    }

    public function getAssigned(): ?object
    {
        return $this->assigned->byCoroutine[$this->getCoroutineId()] ?? null;
    }

    /**
     * @return T|null
     */
    public function getAssignedTo(int $cId): ?object
    {
        return $this->assigned->byCoroutine[$cId] ?? null;
    }

    public function releaseFromCoroutine(): void
    {
        $this->releaseFrom($this->getCoroutineId());
    }

    /**
     * The release for a coroutine the caller has already looked up - the container releases a dozen pools
     * per request and reads the id once for all of them.
     */
    public function releaseFrom(int $cId): void
    {
        if (!isset($this->assigned->byCoroutine[$cId])) {
            return;
        }

        $service = $this->assigned->byCoroutine[$cId];
        unset($this->assigned->byCoroutine[$cId]);
        $this->assignedCount--;

        if (
            ($this->stabilityChecker !== null && !$this->stabilityChecker->isStable($service))
            || ($this->idleLimit !== null && count($this->freePool) >= $this->idleLimit)
        ) {
            $this->unlockPool();
            $this->dispose($service);

            return;
        }

        $this->freePool[] = $service;
        $this->givenBackBy[] = $cId;
        $this->unlockPool();
    }

    public function discardUnstableAssigned(): void
    {
        $cId = $this->getCoroutineId();

        if (!isset($this->assigned->byCoroutine[$cId])) {
            return;
        }

        if ($this->isServiceStable($this->assigned->byCoroutine[$cId])) {
            return;
        }

        // deliberately not returned to the free pool - the same reasoning as the unstable branch of
        // releaseFromCoroutine(), an instance that failed the stability check must not be handed out
        // again. Dropping it here is the whole point: the next get() builds a new one.
        $service = $this->assigned->byCoroutine[$cId];
        unset($this->assigned->byCoroutine[$cId]);
        $this->assignedCount--;
        $this->unlockPool();
        $this->dispose($service);
    }

    public function drain(): void
    {
        $drained = $this->freePool;
        $this->freePool = [];
        $this->givenBackBy = [];

        foreach ($drained as $service) {
            $this->dispose($service);
        }
    }

    /**
     * @return T
     */
    abstract protected function newServiceInstance(): object;

    /**
     * @return T
     */
    private function getServiceToAssign(int $cId): object
    {
        $assigned = $this->freePool === [] ? $this->newServiceInstance() : $this->takeFreeInstance($cId);
        $this->initializer?->initialize($assigned);

        return $assigned;
    }

    /**
     * The one on top whose coroutine has ended - the one given back last, normally - and when every free one is with
     * a coroutine still on its way out, the one given back first, once its coroutine has ended.
     *
     * The one on top is taken from the end of the list, and one below it is swapped with the top before that, so
     * taking one moves no other: a pool keeps as many free instances as it ever had in use at once.
     *
     * @return T
     */
    private function takeFreeInstance(int $cId): object
    {
        $top = count($this->freePool) - 1;

        for ($index = $top; $index >= 0; $index--) {
            if ($this->isStillEnding($this->givenBackBy[$index], $cId)) {
                continue;
            }

            $service = $this->freePool[$index];

            if ($index !== $top) {
                $this->freePool[$index] = $this->freePool[$top];
                $this->givenBackBy[$index] = $this->givenBackBy[$top];
            }

            array_pop($this->freePool);
            array_pop($this->givenBackBy);

            return $service;
        }

        $service = array_shift($this->freePool);
        $givenBackBy = array_shift($this->givenBackBy) ?? 0;

        if ($service === null) {
            return $this->newServiceInstance();
        }

        $yields = 0;

        while ($this->isStillEnding($givenBackBy, $cId)) {
            if ($this->swoole instanceof CoroutineYielding && $yields < self::ENDING_COROUTINE_YIELDS) {
                $yields++;
                $this->swoole->yieldToOtherCoroutines();

                continue;
            }

            new Channel(1)->pop(self::ENDING_COROUTINE_CHECK_SECONDS);
        }

        return $service;
    }

    /**
     * Whether the coroutine that gave an instance back is still running - and is not the one asking, which may take
     * back what it gave.
     */
    private function isStillEnding(int $givenBackBy, int $cId): bool
    {
        return $givenBackBy > 0
            && $givenBackBy !== $cId
            && $this->swoole->getCoroutineContext($givenBackBy) !== null;
    }

    private function getCoroutineId(): int
    {
        return $this->swoole->getCoroutineId();
    }

    private function isServiceStable(object $service): bool
    {
        return $this->stabilityChecker === null || $this->stabilityChecker->isStable($service);
    }

    /**
     * Called once the instance is out of the pool and the pool's lock is given back, so that a disposer that throws
     * leaves the pool as it would be had the instance been disposed of.
     *
     * @param T $service
     */
    private function dispose(object $service): void
    {
        $this->disposer?->dispose($service);
    }

    private function lockPool(): void
    {
        $this->mutex->acquire();
    }

    private function unlockPool(): void
    {
        if (!$this->mutex->isAcquired()) {
            return;
        }

        $this->mutex->release();
    }
}
