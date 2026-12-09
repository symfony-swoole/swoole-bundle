<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\EventDispatcher;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\StabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher\EventDispatcherStabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher\HttpKernelTraceableEventDispatcherStabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher\InterruptedListenerSorting;
use SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher\TraceableEventDispatcherStabilityChecker;
use Symfony\Component\EventDispatcher\Debug\TraceableEventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\Debug\TraceableEventDispatcher as HttpKernelTraceableEventDispatcher;
use Symfony\Component\Stopwatch\Stopwatch;
use Throwable;
use UnexpectedValueException;

#[CoversClass(InterruptedListenerSorting::class)]
#[CoversClass(EventDispatcherStabilityChecker::class)]
#[CoversClass(TraceableEventDispatcherStabilityChecker::class)]
#[CoversClass(HttpKernelTraceableEventDispatcherStabilityChecker::class)]
final class EventDispatcherStabilityCheckerTest extends TestCase
{
    private const string EVENT = 'app.something_happened';

    /**
     * @var list<string>
     */
    private array $called = [];

    private bool $lazyFailed = false;

    /**
     * The request that prompted this: building a lazy listener threw while the debug dispatcher sorted
     * kernel.request, and every later request through that pooled dispatcher went without the router.
     */
    public function testADebugDispatcherThatStoppedSortingWhenAListenerFailedToBeBuiltIsUnstable(): void
    {
        $inner = $this->dispatcherWithAListenerFailingToBeBuiltOnce();
        $dispatcher = new HttpKernelTraceableEventDispatcher($inner, new Stopwatch());

        $this->dispatchFailing($dispatcher);

        $checker = new HttpKernelTraceableEventDispatcherStabilityChecker();

        self::assertStringContainsString(
            'stopped sorting the listeners of ' . self::EVENT,
            $this->errorLogOf(static fn() => self::assertFalse($checker->isStable($dispatcher))),
        );
        $this->assertTheVerdictMatchesTheListenersGiven($dispatcher, ['after', 'before', 'lazy'], false);
    }

    public function testAFirewallsDebugDispatcherThatStoppedSortingIsUnstable(): void
    {
        $dispatcher = new TraceableEventDispatcher(
            $this->dispatcherWithAListenerFailingToBeBuiltOnce(),
            new Stopwatch(),
        );

        $this->dispatchFailing($dispatcher);

        $checker = new TraceableEventDispatcherStabilityChecker();
        $this->errorLogOf(static fn() => self::assertFalse($checker->isStable($dispatcher)));
        $this->assertTheVerdictMatchesTheListenersGiven($dispatcher, ['after', 'before', 'lazy'], false);
    }

    public function testADispatcherWhoseListenersWereAllBuiltIsStable(): void
    {
        $dispatcher = new HttpKernelTraceableEventDispatcher($this->dispatcherWithListeners(), new Stopwatch());
        $dispatcher->dispatch(new stdClass(), self::EVENT);

        $checker = new HttpKernelTraceableEventDispatcherStabilityChecker();

        self::assertSame('', $this->errorLogOf(static fn() => self::assertTrue($checker->isStable($dispatcher))));
        $this->assertTheVerdictMatchesTheListenersGiven($dispatcher, ['after', 'before'], true);
    }

    public function testADispatcherThatGainedAListenerAfterSortingIsStable(): void
    {
        $inner = $this->dispatcherWithListeners();
        $dispatcher = new HttpKernelTraceableEventDispatcher($inner, new Stopwatch());
        $dispatcher->dispatch(new stdClass(), self::EVENT);
        $inner->addListener(self::EVENT, $this->listener('late'), -10);

        self::assertTrue((new HttpKernelTraceableEventDispatcherStabilityChecker())->isStable($dispatcher));
    }

    /**
     * Without a debug dispatcher around it, the dispatcher builds a lazy listener only when it calls it, and
     * builds it again on the next dispatch when that threw - it is left as it was.
     */
    public function testAPlainDispatcherWhoseListenerFailedToBeBuiltIsStable(): void
    {
        $dispatcher = $this->dispatcherWithAListenerFailingToBeBuiltOnce();

        $this->dispatchFailing($dispatcher);

        self::assertTrue((new EventDispatcherStabilityChecker())->isStable($dispatcher));
        $this->assertTheVerdictMatchesTheListenersGiven($dispatcher, ['after', 'before', 'lazy'], true);
    }

    public function testAPlainDispatcherThatStoppedSortingForAGetListenersCallerIsUnstable(): void
    {
        $dispatcher = $this->dispatcherWithAListenerFailingToBeBuiltOnce();

        try {
            $dispatcher->getListeners(self::EVENT);
            self::fail('Building the lazy listener should have failed.');
        } catch (RuntimeException) {
        }

        $checker = new EventDispatcherStabilityChecker();
        $this->errorLogOf(static fn() => self::assertFalse($checker->isStable($dispatcher)));
        $this->assertTheVerdictMatchesTheListenersGiven($dispatcher, ['after', 'before', 'lazy'], false);
    }

    /**
     * @param class-string<StabilityChecker> $checker
     */
    #[DataProvider('checkers')]
    public function testAnythingButTheSupportedDispatcherIsRefused(string $checker, string $supported): void
    {
        self::assertSame($supported, $checker::getSupportedClass());

        $this->expectException(UnexpectedValueException::class);

        (new $checker())->isStable(new stdClass());
    }

    /**
     * @return iterable<string, array{class-string<StabilityChecker>, class-string}>
     */
    public static function checkers(): iterable
    {
        yield 'plain' => [EventDispatcherStabilityChecker::class, EventDispatcher::class];
        yield 'firewall debug' => [TraceableEventDispatcherStabilityChecker::class, TraceableEventDispatcher::class];
        yield 'application debug' => [
            HttpKernelTraceableEventDispatcherStabilityChecker::class,
            HttpKernelTraceableEventDispatcher::class,
        ];
    }

    public function onLazy(): void
    {
        $this->called[] = 'lazy';
    }

    /**
     * Listeners on both sides of the failing one, so a sorting that stops at it leaves one of them out
     * whichever way the Symfony version keeps what it sorted.
     */
    private function dispatcherWithAListenerFailingToBeBuiltOnce(): EventDispatcher
    {
        $dispatcher = $this->dispatcherWithListeners();
        $dispatcher->addListener(self::EVENT, [
            function (): object {
                if (!$this->lazyFailed) {
                    $this->lazyFailed = true;

                    throw new RuntimeException('The listener could not be built.');
                }

                return $this;
            },
            'onLazy',
        ], 0);

        return $dispatcher;
    }

    private function dispatcherWithListeners(): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(self::EVENT, $this->listener('before'), 10);
        $dispatcher->addListener(self::EVENT, $this->listener('after'), -10);

        return $dispatcher;
    }

    private function listener(string $name): callable
    {
        return function () use ($name): void {
            $this->called[] = $name;
        };
    }

    private function dispatchFailing(EventDispatcherInterface $dispatcher): void
    {
        try {
            $dispatcher->dispatch(new stdClass(), self::EVENT);
            self::fail('Building the lazy listener should have failed.');
        } catch (Throwable $e) {
            self::assertSame('The listener could not be built.', $e->getMessage());
        }
    }

    /**
     * What the error log gets while the callback runs.
     */
    private function errorLogOf(callable $callback): string
    {
        $errorLog = (string) tempnam(sys_get_temp_dir(), 'error_log');
        $previous = ini_set('error_log', $errorLog);

        try {
            $callback();

            return (string) file_get_contents($errorLog);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($errorLog);
        }
    }

    /**
     * A dispatcher is broken when getListeners() - what Symfony 8.2's debug dispatcher calls on every
     * dispatch - leaves one of its listeners out. Earlier debug dispatchers re-add the listeners they were
     * given, which makes the dispatcher sort again, so there it is broken only until the next dispatch.
     *
     * @param list<string> $listeners
     */
    private function assertTheVerdictMatchesTheListenersGiven(
        EventDispatcherInterface $dispatcher,
        array $listeners,
        bool $stable,
    ): void {
        $this->called = [];

        foreach ($dispatcher->getListeners(self::EVENT) as $listener) {
            $listener();
        }

        sort($this->called);

        if ($stable) {
            self::assertSame($listeners, $this->called);
        } else {
            self::assertNotSame($listeners, $this->called);
        }
    }
}
