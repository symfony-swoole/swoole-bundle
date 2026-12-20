<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\Runtime\Watch;

use Symfony\Component\Process\Process;

/**
 * Stops a spawned process together with everything it spawned.
 *
 * Process::stop() signals the process that was started and nothing else. For a swoole server that is
 * the master alone, and it is enough only while the master exits on the SIGTERM, taking its manager and
 * workers with it. When it does not - workers mid-request, a raised max_wait_time - Process::stop()
 * reaches the end of its timeout and sends SIGKILL, which cannot be handled and so cannot be passed on.
 * The manager is reparented to init, keeps its workers, and they keep the listen socket. Whatever tries
 * to bind that port next fails, and goes on failing.
 *
 * So the tree is read before anything is signalled - once the master is gone its children have been
 * reparented and nothing connects them to it any more - and whatever survives is killed explicitly.
 */
final readonly class ProcessStopper
{
    /**
     * How long anything killed is given to disappear before the caller is allowed to continue.
     */
    private const float REAP_TIMEOUT_S = 5.0;

    private const int SIGNAL_KILL = 9;

    /**
     * Linux's number; it is sent only where /proc was read, which is Linux.
     */
    private const int SIGNAL_STOP = 19;

    private const int SIGNAL_TERMINATE = 15;

    private const int SIGNAL_EXISTENCE = 0;

    private const int POLL_US = 50_000;

    public function __construct(private ProcessTree $tree = new ProcessTree()) {}

    /**
     * Stops the process and returns what had to be killed, which is empty when it stopped on its own.
     *
     * @param float $timeout seconds the process is given before it is taken apart by force
     * @return list<int> pids that outlived the stop and were killed
     */
    public function stop(Process|ServerProcess $process, float $timeout): array
    {
        $pid = $process->getPid();
        $tree = $pid === null ? [] : $this->tree->of($pid);

        if ($process->isRunning()) {
            $process->stop($timeout);
        }

        $killed = $this->tree->kill($tree, self::SIGNAL_KILL);

        if ($killed !== []) {
            $this->awaitGone($killed);
        }

        return $killed;
    }

    /**
     * Stops a process this one did not start, together with everything below it: a daemonized server,
     * found through its pid file, that is about to be replaced.
     *
     * The tree is read before the master is signalled, for the reason stop() reads it first. The master
     * is then asked to stop, and the whole tree - not only the master - is given the timeout to go: the
     * server that replaces it binds the same port, and a manager or worker still on its way out holds
     * it until it is gone. Whatever is still there at the end is killed.
     *
     * The tree comes from /proc. Where there is none, the master is all that is known, and the only
     * thing that can be asked about it is whether a signal still reaches it. Signals are sent with
     * ext-posix, which the caller has to make sure of: without it nothing is signalled at all.
     *
     * @param float $timeout seconds the server is given before it is taken apart by force
     * @return list<int> pids that outlived the timeout and were killed
     */
    public function stopPid(int $pid, float $timeout): array
    {
        $tree = $this->tree->of($pid);
        $procReadable = $this->tree->stateOf($pid) !== null;

        $this->signal($pid, self::SIGNAL_TERMINATE);

        $deadline = microtime(true) + $timeout;

        while ($this->anyAlive($tree, $procReadable)) {
            if (microtime(true) >= $deadline) {
                $killed = $this->tree->kill($tree, self::SIGNAL_KILL);

                if (!$procReadable && $this->signal($pid, self::SIGNAL_EXISTENCE)) {
                    $this->signal($pid, self::SIGNAL_KILL);
                    $killed = [$pid];
                }

                $this->awaitGone($killed, $procReadable);

                return $killed;
            }

            usleep(self::POLL_US);
        }

        return [];
    }

    /**
     * Kills a process this one did not start, together with everything below it, without asking it to
     * stop first: a daemonized server that swoole:server:stop --no-delay takes down.
     *
     * Killing the master alone is not enough: on Swoole its manager is reparented to init, keeps its
     * workers, and they keep the listen socket. So the tree is read first, and all of it is stopped
     * before any of it is killed, so that a manager cannot see a worker die and fork a new one that is
     * not in the tree that was read.
     *
     * Where there is no /proc, the master is all that is known, and it alone is killed. Signals are sent
     * with ext-posix, which the caller has to make sure of: without it nothing is signalled at all.
     *
     * @return list<int> pids that were killed
     */
    public function killPid(int $pid): array
    {
        if ($this->tree->stateOf($pid) === null) {
            if (!$this->signal($pid, self::SIGNAL_KILL)) {
                return [];
            }

            $this->awaitGone([$pid], procReadable: false);

            return [$pid];
        }

        $tree = $this->tree->of($pid);
        $this->tree->kill($tree, self::SIGNAL_STOP);
        $killed = $this->tree->kill($tree, self::SIGNAL_KILL);
        $this->awaitGone($killed);

        return $killed;
    }

    /**
     * Nothing may take the port until these are gone, so the caller waits for them rather than racing
     * them.
     *
     * @param list<int> $pids
     */
    private function awaitGone(array $pids, bool $procReadable = true): void
    {
        $deadline = microtime(true) + self::REAP_TIMEOUT_S;

        while (microtime(true) < $deadline) {
            if (!$this->anyAlive($pids, $procReadable)) {
                return;
            }

            usleep(self::POLL_US);
        }
    }

    /**
     * @param list<int> $pids
     */
    private function anyAlive(array $pids, bool $procReadable): bool
    {
        if (!$procReadable) {
            return array_filter($pids, fn(int $pid): bool => $this->signal($pid, self::SIGNAL_EXISTENCE)) !== [];
        }

        return array_filter($pids, $this->tree->isRunning(...)) !== [];
    }

    private function signal(int $pid, int $signal): bool
    {
        return function_exists('posix_kill') && @posix_kill($pid, $signal);
    }
}
