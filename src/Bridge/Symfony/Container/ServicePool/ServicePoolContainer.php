<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool;

use Swoole\Coroutine;
use Throwable;

final class ServicePoolContainer
{
    /**
     * @var array<int, ServicePoolEntry<object>>
     */
    private array $poolEntries = [];

    /**
     * @var array<int, array<int, ServicePoolEntry<object>>>
     */
    private array $poolEntriesToReset = [];

    /**
     * Entries of pools that track their own assignments (BaseServicePool), by spl_object_id() of the pool.
     *
     * @var array<int, ServicePoolEntry<object>>
     */
    private array $trackedEntries = [];

    /**
     * Entries of every other pool, visited on each cycle as before.
     *
     * @var array<int, ServicePoolEntry<object>>
     */
    private array $untrackedEntries = [];

    /**
     * The entries of $poolEntriesToReset again, by priority and then by spl_object_id() of the pool, for the
     * priorities that hold only tracked pools: those are intersected with the pools a coroutine touched
     * instead of walked whole. A priority holding any other pool stays out and is walked as before.
     *
     * @var array<int, array<int, ServicePoolEntry<object>>>
     */
    private array $trackedEntriesToReset = [];

    /**
     * @param array<int, ServicePoolEntry<object>> $poolEntries
     */
    public function __construct(array $poolEntries)
    {
        foreach ($poolEntries as $poolEntry) {
            $this->addPoolEntry($poolEntry);
        }
    }

    /**
     * @param ServicePoolEntry<object> $poolEntry
     */
    public function addPoolEntry(ServicePoolEntry $poolEntry): void
    {
        $this->poolEntries[] = $poolEntry;

        if ($poolEntry->pool instanceof BaseServicePool) {
            $this->trackedEntries[spl_object_id($poolEntry->pool)] = $poolEntry;
        } else {
            $this->untrackedEntries[] = $poolEntry;
        }

        if ($poolEntry->resetter === null) {
            return;
        }

        if (!isset($this->poolEntriesToReset[$poolEntry->resetPriority])) {
            $this->poolEntriesToReset[$poolEntry->resetPriority] = [];
        }

        $this->poolEntriesToReset[$poolEntry->resetPriority][] = $poolEntry;
        $this->indexTrackedEntriesToReset($poolEntry->resetPriority);
    }

    /**
     * Nothing here may throw.
     *
     * This runs from a Co::defer() callback registered by CoWrapper::defer(), which is to say from the
     * very end of a coroutine, where there is no caller left to catch anything. A throwable
     * escaping from here is an uncaught fatal that takes the whole worker down with it - one request
     * resetting one service badly, and every other request in flight on that worker dies with it:
     *
     *   ERROR php_openswoole_server_rshutdown(): Fatal error: Uncaught Exception:
     *   ... in SimpleResetter->reset(Object(Twig\Environment))
     *   WARNING Server::check_worker_exit_status(): worker(pid=190, id=1) abnormal exit, status=255
     *
     * So every step is guarded individually and the cycle carries on: one service failing to reset must
     * not stop the rest from being reset, and above all must not stop them being released - a coroutine
     * that dies still holding its pool entries takes those instances out of circulation for good, and
     * enough of those exhaust the pool and hang the worker instead of killing it.
     */
    public function releaseFromCoroutine(): void
    {
        // the reset cycle has to be executed before releasing the services back to the pool
        // to not get assigned too early to other coroutines which can cause deadlocks
        // during the reset cycle if there are dependencies among released and not released services
        $cId = self::coroutineId();
        $this->runResetters(BaseServicePool::touchedIn($cId), $cId);
        // read again: a resetter can itself go through a pooled proxy and assign one more instance
        $touched = BaseServicePool::touchedIn($cId);
        BaseServicePool::forgetTouchedIn($cId);

        foreach (array_keys($touched) as $poolId) {
            $poolEntry = $this->trackedEntries[$poolId] ?? null;

            if ($poolEntry === null) {
                continue;
            }

            try {
                /** @var BaseServicePool<object> $pool */
                $pool = $poolEntry->pool;
                $pool->releaseFrom($cId);
            } catch (Throwable $throwable) {
                $this->report('release', $poolEntry->pool::class, $throwable);
            }
        }

        foreach ($this->untrackedEntries as $poolEntry) {
            try {
                $poolEntry->pool->releaseFromCoroutine();
            } catch (Throwable $throwable) {
                $this->report('release', $poolEntry->pool::class, $throwable);
            }
        }
    }

    /**
     * The same cycle as releaseFromCoroutine(), minus the release.
     *
     * A coroutine that handles one unit of work and ends - an http request, a swoole task - gets its
     * instances back into circulation from the Co::defer() callback, and the stability check there is
     * what keeps a broken one out of the free pool. A loop that stays in a single coroutine across many
     * units of work - messenger:consume in a task worker, or run as a plain console command with no
     * coroutine at all - never reaches that point until it exits, so releasing between units would be
     * both pointless and wrong: the instances are about to be handed straight back to the same
     * coroutine.
     *
     * What such a loop still needs is the rest of it. The resetters clear per-unit state, and the
     * stability check has to be applied without the release, or an instance that has gone bad stays
     * assigned for the life of the process - a closed EntityManager being the case that prompted this,
     * where every later message dies on "The EntityManager is closed."
     *
     * Guarded exactly like releaseFromCoroutine(), for the weaker of the same reasons: this one does
     * have a caller that could catch, but one service failing to reset must still not stop the others
     * from being reset, nor cost the loop every message that follows.
     */
    public function resetInCoroutine(): void
    {
        $cId = self::coroutineId();
        $this->runResetters(BaseServicePool::touchedIn($cId), $cId);
        $this->discardUnstableInCoroutine();
    }

    /**
     * Only the stability half of resetInCoroutine(): an instance that went bad is dropped, nothing is reset.
     *
     * For a messenger worker at the moment a message fails, which is before the worker is done with it: the
     * retry, the failure transport and the failure listeners - logging included - still have to see the
     * message's state, and the resetters would clear it (a fingers_crossed handler resetting its buffer
     * before the failure is logged loses the very trail it exists to keep). What cannot wait is a broken
     * instance, such as a connection the retry is about to be sent on.
     */
    public function discardUnstableInCoroutine(): void
    {
        foreach ($this->poolEntries as $poolEntry) {
            try {
                $poolEntry->pool->discardUnstableAssigned();
            } catch (Throwable $throwable) {
                $this->report('discard', $poolEntry->pool::class, $throwable);
            }
        }
    }

    /**
     * Destroys what the pools hold for nobody, for a worker about to end - called from inside a coroutine, the
     * last one it runs, so that what the instances do on their way out still can (see ServicePool::drain()).
     *
     * The calling coroutine's own instances are given back first, the way its end would give them back, so that
     * they go too; what other coroutines still hold stays with them. Guarded like the release cycle: one pool
     * failing to let go must not keep the others from it.
     */
    public function drain(): void
    {
        $this->releaseFromCoroutine();

        foreach ($this->poolEntries as $poolEntry) {
            try {
                $poolEntry->pool->drain();
            } catch (Throwable $throwable) {
                $this->report('drain', $poolEntry->pool::class, $throwable);
            }
        }
    }

    public function count(): int
    {
        return count($this->poolEntries);
    }

    /**
     * @param array<int, true> $touched spl_object_id() of the tracked pools that assigned to this coroutine
     */
    private function runResetters(array $touched, int $cId): void
    {
        foreach ($this->poolEntriesToReset as $priority => $prioritizedPoolEntries) {
            $trackedOnly = $this->trackedEntriesToReset[$priority] ?? null;

            if ($trackedOnly !== null) {
                // order kept: array_intersect_key() keeps the order of its first argument
                foreach (array_intersect_key($trackedOnly, $touched) as $poolEntry) {
                    /** @var BaseServicePool<object> $pool */
                    $pool = $poolEntry->pool;
                    $this->runResetter($poolEntry, $pool->getAssignedTo($cId));
                }

                continue;
            }

            foreach ($prioritizedPoolEntries as $poolEntry) {
                if ($poolEntry->pool instanceof BaseServicePool && !isset($touched[spl_object_id($poolEntry->pool)])) {
                    continue;
                }

                $this->runResetter($poolEntry, $poolEntry->pool->getAssigned());
            }
        }
    }

    /**
     * @param ServicePoolEntry<object> $poolEntry
     */
    private function runResetter(ServicePoolEntry $poolEntry, ?object $instance): void
    {
        if ($instance === null || $poolEntry->resetter === null) {
            return;
        }

        try {
            $poolEntry->resetter->reset($instance);
        } catch (Throwable $throwable) {
            $this->report('reset', $instance::class, $throwable);
        }
    }

    private function indexTrackedEntriesToReset(int $priority): void
    {
        $byPool = [];

        foreach ($this->poolEntriesToReset[$priority] as $poolEntry) {
            if (!$poolEntry->pool instanceof BaseServicePool) {
                unset($this->trackedEntriesToReset[$priority]);

                return;
            }

            $byPool[spl_object_id($poolEntry->pool)] = $poolEntry;
        }

        $this->trackedEntriesToReset[$priority] = $byPool;
    }

    /**
     * Reported to the error log rather than through the application's logger, which is itself pooled
     * and, by the time the release loop is running, may already have been handed back - asking for it
     * again here would check an instance out of the pool that nothing is left to return.
     *
     * Deliberately loud about which service it was: a failure swallowed here is one nobody would
     * otherwise hear about, since the request it belonged to has already answered.
     */
    private function report(string $stage, string $subject, Throwable $throwable): void
    {
        error_log(sprintf(
            'Service pool %s failed for %s: %s: %s',
            $stage,
            $subject,
            $throwable::class,
            $throwable->getMessage(),
        ));
    }

    /**
     * Straight from Swoole: this runs for every request, and the adapter costs two more calls.
     */
    private static function coroutineId(): int
    {
        /** @var int $cId */
        $cId = Coroutine::getCid();

        return $cId;
    }
}
