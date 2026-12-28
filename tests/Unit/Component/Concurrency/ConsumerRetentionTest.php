<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Component\Concurrency;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine\Scheduler;
use SwooleBundle\SwooleBundle\Bridge\OpenSwoole\OpenSwoole;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole as SwooleAdapter;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Common\System\Extension;
use SwooleBundle\SwooleBundle\Component\Concurrency\ConsumerRetention;
use SwooleBundle\SwooleBundle\Component\Concurrency\DrainMarker;
use SwooleBundle\SwooleBundle\Component\Concurrency\SerialQueue;
use SwooleBundle\SwooleBundle\Component\Concurrency\TaskMarker;
use SwooleBundle\SwooleBundle\Component\Concurrency\WakeMarker;

final class ConsumerRetentionTest extends TestCase
{
    // phpcs:disable SlevomatCodingStandard.PHP.DisallowReference.DisallowedInheritingVariableByReference
    /**
     * Each queue is woken from a coroutine of its own. Would the first of them still have to load the marker, the
     * file read would hand over to the second, which PHP then tells that there is no such class.
     */
    #[RunInSeparateProcess]
    public function testReleasingWakesSeveralQueuesWhileLoadingAClassYields(): void
    {
        $swoole = $this->swoole();
        $swoole->enableCoroutines();
        $loading = [];
        spl_autoload_register(static function (string $class) use ($swoole, &$loading): void {
            if ($class !== WakeMarker::class) {
                return;
            }

            $loading[] = $swoole->getCoroutineId();
            usleep(10_000);
        }, prepend: true);

        try {
            $released = 0;
            $retention = new ConsumerRetention();
            $scheduler = new Scheduler();
            $scheduler->add(static function () use ($swoole, $retention, &$released): void {
                $retention->retain();
                $queues = [];

                for ($i = 0; $i < 2; $i++) {
                    $queues[] = $queue = new SerialQueue(
                        $swoole,
                        static function (mixed $payload): void {},
                        SerialQueue::DEFAULT_CAPACITY,
                        static function () use (&$released): void {
                            ++$released;
                        },
                        60.0,
                        $retention,
                    );
                    $queue->submit('payload');
                }

                usleep(10_000);

                foreach ($queues as $queue) {
                    go($queue->wakeIdleConsumer(...));
                }

                usleep(50_000);
                $retention->release();
            });
            $scheduler->start();

            self::assertSame(2, $released);
            self::assertCount(1, $loading);
        } finally {
            $swoole->disableCoroutines();
        }
    }

    #[RunInSeparateProcess]
    public function testRetainingLoadsWhatCoroutinesWouldOtherwiseLoadTogether(): void
    {
        $markers = [DrainMarker::class, TaskMarker::class, WakeMarker::class];
        $loaded = static fn(string $class): bool => class_exists($class, false);
        self::assertSame([], array_filter($markers, $loaded));

        new ConsumerRetention()->retain();

        self::assertSame($markers, array_filter($markers, $loaded));
    }

    private function swoole(): Swoole
    {
        return extension_loaded(Extension::SWOOLE) ? new SwooleAdapter() : new OpenSwoole();
    }
}
