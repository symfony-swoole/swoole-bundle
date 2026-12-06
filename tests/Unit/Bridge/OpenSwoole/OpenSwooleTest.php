<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\OpenSwoole;

use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\OpenSwoole\OpenSwoole;
use SwooleBundle\SwooleBundle\Bridge\OpenSwoole\WaitGroup;
use SwooleBundle\SwooleBundle\Common\System\Extension;
use SwooleBundle\SwooleBundle\Coroutine\CoroutinePool;

final class OpenSwooleTest extends TestCase
{
    public function testCpuCoresCount(): void
    {
        if (!extension_loaded(Extension::OPENSWOOLE)) {
            self::markTestSkipped(sprintf('Extension %s is not loaded.', Extension::OPENSWOOLE));
        }

        $swoole = new OpenSwoole();
        $cpuCoresCount = $swoole->cpuCoresCount();

        $this->assertGreaterThan(0, $cpuCoresCount);
    }

    public function testWaitGroup(): void
    {
        if (!extension_loaded(Extension::OPENSWOOLE)) {
            self::markTestSkipped(sprintf('Extension %s is not loaded.', Extension::OPENSWOOLE));
        }

        $swoole = new OpenSwoole();
        $waitGroup = $swoole->waitGroup();

        $this->assertInstanceOf(WaitGroup::class, $waitGroup);
    }

    /**
     * The generated proxies run this expression in place of getCoroutineId(), so the two must agree, outside a
     * coroutine and inside one.
     */
    public function testCoroutineIdExpressionEvaluatesToTheCoroutineId(): void
    {
        if (!extension_loaded(Extension::OPENSWOOLE)) {
            self::markTestSkipped(sprintf('Extension %s is not loaded.', Extension::OPENSWOOLE));
        }

        $swoole = new OpenSwoole();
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
