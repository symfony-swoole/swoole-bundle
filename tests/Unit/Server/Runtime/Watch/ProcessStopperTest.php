<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Server\Runtime\Watch;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Server\Runtime\Watch\ProcessStopper;
use SwooleBundle\SwooleBundle\Server\Runtime\Watch\ProcessTree;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Stopping a process that will not stop, and what happens to what it started.
 *
 * A swoole server is the case this exists for: master, manager, workers, of which only the master was
 * started by the supervisor. Killing the master alone reparents the manager to init and leaves it
 * holding the listen socket, so the next server cannot bind the port.
 *
 * A real swoole server is not what this test uses. Reproducing the case there means killing a server
 * at the exact moment its workers are busy - slow to set up, and it did not reproduce reliably. The
 * behaviour under test is not swoole's, it is the stopper's: a process that ignores SIGTERM and has a
 * child of its own is the same shape and takes a second.
 *
 * @see ProcessStopper
 */
#[CoversClass(ProcessStopper::class)]
final class ProcessStopperTest extends TestCase
{
    private string $directory;

    /**
     * @var list<Process>
     */
    private array $started = [];

    #[Override]
    protected function setUp(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('ext-pcntl and ext-posix are required to build a process that refuses to stop.');
        }

        $this->directory = sys_get_temp_dir() . '/swoole-bundle-stopper-' . bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
    }

    #[Override]
    protected function tearDown(): void
    {
        // Nothing this test started may outlive it, whatever the assertions did.
        foreach ($this->started as $process) {
            $pid = $process->getPid();

            if ($pid !== null) {
                new ProcessTree()->kill(new ProcessTree()->of($pid), 9);
            }

            $process->stop(1.0);
        }

        new Filesystem()->remove($this->directory);
    }

    public function testThatAProcessWhichStopsOnItsOwnIsNotKilled(): void
    {
        $process = $this->startTree(ignoresTermination: false);

        $killed = new ProcessStopper()->stop($process, 5.0);

        self::assertSame([], $killed, 'It stopped when it was asked to, so nothing needed killing.');
    }

    /**
     * The case the supervisor used to get wrong: the parent is killed, and its child - reparented to
     * init - keeps whatever the parent was holding.
     */
    public function testThatTheChildOfAProcessThatHadToBeKilledIsKilledToo(): void
    {
        $process = $this->startTree(ignoresTermination: true);
        $pid = $process->getPid();
        self::assertIsInt($pid);

        $tree = new ProcessTree();
        $children = array_values(array_filter($tree->of($pid), static fn(int $each): bool => $each !== $pid));
        self::assertNotSame([], $children, 'The fixture did not produce a child to be left behind.');

        $killed = new ProcessStopper()->stop($process, 1.0);

        self::assertNotSame([], $killed, 'A process ignoring SIGTERM has to be killed.');
        self::assertSame(
            [],
            array_values(array_filter($children, $tree->isRunning(...))),
            'The child outlived the stop. In a swoole server that child is the manager, and it keeps '
            . 'the listen socket the next server needs.',
        );
    }

    /**
     * A daemonized server is stopped by its pid, not through a Process this one started.
     */
    public function testThatAServerStoppedByItsPidWhichStopsOnItsOwnIsNotKilled(): void
    {
        $process = $this->startTree(ignoresTermination: false);
        $pid = $process->getPid();
        self::assertIsInt($pid);
        $tree = new ProcessTree()->of($pid);

        $killed = new ProcessStopper()->stopPid($pid, 5.0);

        self::assertSame([], $killed, 'It stopped when it was asked to, so nothing needed killing.');
        self::assertSame([], array_values(array_filter($tree, new ProcessTree()->isRunning(...))));
    }

    /**
     * What a restart binds the port after: nothing of the old tree may be left holding it.
     */
    public function testThatAServerStoppedByItsPidIsTakenApartWhenItWillNotStop(): void
    {
        $process = $this->startTree(ignoresTermination: true);
        $pid = $process->getPid();
        self::assertIsInt($pid);
        $tree = new ProcessTree()->of($pid);

        $killed = new ProcessStopper()->stopPid($pid, 1.0);

        self::assertContains($pid, $killed, 'A process ignoring SIGTERM has to be killed.');
        self::assertSame(
            [],
            array_values(array_filter($tree, new ProcessTree()->isRunning(...))),
            'Part of the tree outlived the stop, and would hold the port the next server binds.',
        );
    }

    /**
     * Without /proc nothing is known of the tree but the master, and whether a signal still reaches it.
     * That is waited for, and the master killed when it does not go.
     */
    public function testThatWithoutProcTheMasterIsStillWaitedForAndKilled(): void
    {
        $process = $this->startTree(ignoresTermination: true);
        $pid = $process->getPid();
        self::assertIsInt($pid);

        // Read through the real /proc, so that the child the stopper cannot know of is not left behind:
        // tearDown() would look for it under a master that is gone.
        $tree = new ProcessTree()->of($pid);

        $started = microtime(true);
        $killed = new ProcessStopper(new ProcessTree($this->directory . '/no-proc'))->stopPid($pid, 1.0);
        $stopped = microtime(true) - $started;

        new ProcessTree()->kill($tree, 9);

        self::assertGreaterThanOrEqual(1.0, $stopped, 'The master was not waited for.');
        self::assertSame([$pid], $killed);
        self::assertFalse(new ProcessTree()->isRunning($pid), 'The master outlived the stop.');
    }

    /**
     * swoole:server:stop --no-delay: the whole tree goes at once, without being asked to stop first.
     */
    public function testThatAServerKilledByItsPidIsKilledWhole(): void
    {
        // well behaved, so that only the SIGKILL could have taken the child down with the parent
        $process = $this->startTree(ignoresTermination: false);
        $pid = $process->getPid();
        self::assertIsInt($pid);
        $tree = new ProcessTree()->of($pid);
        self::assertCount(2, $tree);

        $killed = new ProcessStopper()->killPid($pid);

        self::assertEqualsCanonicalizing($tree, $killed);
        self::assertSame(
            [],
            array_values(array_filter($tree, new ProcessTree()->isRunning(...))),
            'Part of the tree outlived the kill, and would hold the port the next server binds.',
        );
    }

    /**
     * Without /proc nothing is known of the tree but the master, so the master is what is killed.
     */
    public function testThatWithoutProcTheMasterIsKilled(): void
    {
        $process = $this->startTree(ignoresTermination: true);
        $pid = $process->getPid();
        self::assertIsInt($pid);
        $tree = new ProcessTree()->of($pid);

        $killed = new ProcessStopper(new ProcessTree($this->directory . '/no-proc'))->killPid($pid);

        new ProcessTree()->kill($tree, 9);

        self::assertSame([$pid], $killed);
        self::assertFalse(new ProcessTree()->isRunning($pid), 'The master outlived the kill.');
    }

    public function testThatAPidThatIsGoneIsNotKilled(): void
    {
        $process = $this->startTree(ignoresTermination: false);
        $pid = $process->getPid();
        self::assertIsInt($pid);
        new ProcessStopper()->stopPid($pid, 5.0);

        self::assertSame([], new ProcessStopper()->killPid($pid));
    }

    /**
     * Builds a parent with one child. The parent optionally ignores SIGTERM, which is what makes
     * Process::stop() fall through to SIGKILL - the signal the parent cannot pass on.
     */
    private function startTree(bool $ignoresTermination): Process
    {
        $script = sprintf('%s/tree-%s.php', $this->directory, $ignoresTermination ? 'stubborn' : 'wellbehaved');

        // Well behaved is what a swoole master does: on SIGTERM it takes its children with it. Stubborn
        // ignores the signal, so Process::stop() falls through to the SIGKILL it cannot pass on.
        $onTermination = $ignoresTermination
            ? 'static function (): void {}'
            : 'static function () use ($child): void { posix_kill($child, SIGKILL); exit(0); }';

        file_put_contents($script, <<<PHP
            <?php
            \$child = pcntl_fork();

            if (\$child === 0) {
                sleep(120);
                exit(0);
            }

            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, {$onTermination});
            touch(__FILE__ . '.ready');

            // A signal that is handled cuts sleep() short, so a parent that slept once would leave as soon
            // as it had ignored the signal.
            \$deadline = time() + 120;

            while (time() < \$deadline) {
                sleep(1);
            }
            PHP);

        $process = new Process([PHP_BINARY, $script]);
        $process->setTimeout(null);
        $process->start();
        $this->started[] = $process;

        $this->awaitChild($process, $script . '.ready');

        return $process;
    }

    /**
     * Until the child exists and the parent has its SIGTERM handler: a signal sent before then meets the
     * default action, and a parent meant to ignore it dies of it instead.
     */
    private function awaitChild(Process $process, string $readyFile): void
    {
        $tree = new ProcessTree();
        $deadline = microtime(true) + 5.0;

        while (microtime(true) < $deadline) {
            $pid = $process->getPid();

            if ($pid !== null && count($tree->of($pid)) > 1 && file_exists($readyFile)) {
                return;
            }

            usleep(50_000);
        }

        self::fail('The fixture process never forked a child.');
    }
}
