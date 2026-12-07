<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Swoole;

use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Swoole\WaitGroup;
use SwooleBundle\SwooleBundle\Common\System\Extension;
use SwooleBundle\SwooleBundle\Coroutine\CoroutinePool;

final class SwooleTest extends TestCase
{
    public function testCpuCoresCount(): void
    {
        if (!extension_loaded(Extension::SWOOLE)) {
            self::markTestSkipped(sprintf('Extension %s is not loaded.', Extension::SWOOLE));
        }

        $swoole = new Swoole();
        $cpuCoresCount = $swoole->cpuCoresCount();

        $this->assertGreaterThan(0, $cpuCoresCount);
    }

    public function testWaitGroup(): void
    {
        if (!extension_loaded(Extension::SWOOLE)) {
            self::markTestSkipped(sprintf('Extension %s is not loaded.', Extension::SWOOLE));
        }

        $swoole = new Swoole();
        $waitGroup = $swoole->waitGroup();

        $this->assertInstanceOf(WaitGroup::class, $waitGroup);
    }

    /**
     * The generated proxies run this expression in place of getCoroutineId(), so the two must agree, outside a
     * coroutine and inside one.
     */
    public function testCoroutineIdExpressionEvaluatesToTheCoroutineId(): void
    {
        if (!extension_loaded(Extension::SWOOLE)) {
            self::markTestSkipped(sprintf('Extension %s is not loaded.', Extension::SWOOLE));
        }

        $swoole = new Swoole();
        $evaluate = static fn(): mixed => eval('return ' . $swoole->coroutineIdExpression() . ';');
        $inside = [];

        self::assertSame($swoole->getCoroutineId(), $evaluate());

        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference.DisallowedInheritingVariableByReference
        CoroutinePool::fromCoroutines(static function () use ($swoole, $evaluate, &$inside): void {
            $inside = [$swoole->getCoroutineId(), $evaluate()];
        })->run();

        self::assertGreaterThan(0, $inside[0]);
        self::assertSame($inside[0], $inside[1]);
    }
}
