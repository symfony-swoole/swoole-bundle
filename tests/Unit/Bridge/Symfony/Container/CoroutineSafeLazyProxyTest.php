<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\BlockingContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeLazyProxy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\LazyObjectMemory;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Coroutine\CoroutinePool;
use SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost\Service;
use Throwable;

/**
 * A lazy proxy touched by several coroutines at once, the first of them yielding in the factory.
 */
#[CoversClass(CoroutineSafeLazyProxy::class)]
#[CoversClass(LazyObjectMemory::class)]
#[RequiresPhp('>= 8.4.0')]
final class CoroutineSafeLazyProxyTest extends TestCase
{
    private const int COROUTINES = 4;

    private const string BUILT = '[1,2,3] built secret id-1';

    private Swoole $swoole;

    private int $builds = 0;

    #[Override]
    protected function setUp(): void
    {
        $this->swoole = SystemSwooleFactory::newFactoryInstance()->newInstance();
        BlockingContainer::initializeMutex($this->swoole);
        Service::$destructed = 0;
        Service::$registered = [];
    }

    public function testTheFactoryIsNotCalledUntilTheProxyIsTouched(): void
    {
        $proxy = $this->proxy();

        self::assertTrue((new ReflectionClass(Service::class))->isUninitializedLazyObject($proxy));
        self::assertSame(0, $this->builds);
    }

    public function testEveryCoroutineSeesTheInstanceWholeAndTheFactoryIsCalledOnce(): void
    {
        $proxy = $this->proxy();

        self::assertSame(
            array_fill(0, self::COROUTINES, self::BUILT),
            $this->fromCoroutines(static fn(): string => $proxy->describe()),
        );
        self::assertSame(1, $this->builds);
    }

    public function testACoroutineReadingAPropertyWaitsForItAsWell(): void
    {
        $proxy = $this->proxy();

        self::assertSame(
            array_fill(0, self::COROUTINES, '[1,2,3] built'),
            $this->fromCoroutines(static fn(): string => json_encode($proxy->items) . ' ' . $proxy->name),
        );
        self::assertSame(1, $this->builds);
    }

    public function testItIsAnInitializedProxyOfTheOneInstanceAfterwards(): void
    {
        $proxy = $this->proxy();
        $reflector = new ReflectionClass(Service::class);
        /** @var list<Service> $instances */
        $instances = [];

        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $this->fromCoroutines(static function () use ($proxy, $reflector, &$instances): string {
            /** @var Service $instance */
            $instance = $reflector->initializeLazyObject($proxy);
            $instances[] = $instance;

            return '';
        });

        self::assertFalse($reflector->isUninitializedLazyObject($proxy));
        self::assertCount(self::COROUTINES, $instances);
        self::assertNotSame($proxy, $instances[0]);

        foreach ($instances as $instance) {
            self::assertSame($instances[0], $instance);
        }

        $proxy->rename('renamed through the proxy');
        self::assertSame('renamed through the proxy', $instances[0]->name);
        self::assertSame($instances[0], $reflector->initializeLazyObject($proxy));
    }

    /**
     * PHP is not written for a factory to return a second time for the same proxy. What it kept of the first
     * has to come out right: one reference to the instance, which goes with the proxy.
     */
    public function testTheInstanceLivesExactlyAsLongAsTheProxy(): void
    {
        // what other tests left to the cycle collector is not this test's to count
        gc_collect_cycles();
        Service::$destructed = 0;

        $proxy = $this->proxy();
        $this->fromCoroutines(static fn(): string => $proxy->describe());

        gc_collect_cycles();
        self::assertSame(0, Service::$destructed);
        self::assertSame(self::BUILT, $proxy->describe());

        unset($proxy);

        self::assertSame(1, Service::$destructed);
    }

    public function testACycleCollectionWhileCoroutinesWaitFindsTheProxyInOrder(): void
    {
        $proxy = $this->proxy(static function (): void {
            gc_collect_cycles();
        });

        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $results = $this->fromCoroutines(static function () use ($proxy): string {
            $described = $proxy->describe();
            gc_collect_cycles();

            return $described;
        });

        self::assertSame(array_fill(0, self::COROUTINES, self::BUILT), $results);
    }

    /**
     * As with a proxy of PHP's own: the coroutine whose factory failed gets the exception, the proxy is lazy
     * again, and the next coroutine calls the factory.
     */
    public function testAFailedFactoryIsCalledAgainByTheNextCoroutine(): void
    {
        $attempts = 0;
        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $proxy = $this->proxy(static function () use (&$attempts): void {
            ++$attempts;

            if ($attempts === 1) {
                throw new RuntimeException('the first call fails');
            }
        });

        $results = $this->fromCoroutines(static fn(): string => $proxy->describe());

        self::assertSame(RuntimeException::class . ': the first call fails', $results[0]);
        self::assertSame(array_fill(1, self::COROUTINES - 1, self::BUILT), array_slice($results, 1, null, true));
        self::assertSame(2, $this->builds);
    }

    public function testAFactoryThatAlwaysFailsLeavesTheProxyLazy(): void
    {
        $proxy = $this->proxy(static function (): void {
            throw new RuntimeException('never built');
        });

        self::assertSame(
            array_fill(0, self::COROUTINES, RuntimeException::class . ': never built'),
            $this->fromCoroutines(static fn(): string => $proxy->describe()),
        );
        self::assertTrue((new ReflectionClass(Service::class))->isUninitializedLazyObject($proxy));
        self::assertSame(self::COROUTINES, $this->builds);
    }

    /**
     * PHP's own refusal, for every coroutine, and nothing kept of what the factory returned.
     */
    public function testWhatPhpRefusesAsAnInstanceIsRefusedForEveryCoroutine(): void
    {
        $never = $this->swoole->waitGroup(1);
        $proxy = CoroutineSafeLazyProxy::create(Service::class, function () use ($never): object {
            ++$this->builds;
            $never->wait(0.05);

            return new stdClass();
        });
        self::assertInstanceOf(Service::class, $proxy);

        $results = $this->fromCoroutines(static fn(): string => $proxy->describe());

        foreach ($results as $result) {
            self::assertStringStartsWith('TypeError: The real instance class stdClass is not compatible', $result);
        }

        self::assertTrue((new ReflectionClass(Service::class))->isUninitializedLazyObject($proxy));
        self::assertSame(self::COROUTINES, $this->builds);
    }

    /**
     * What a waiting coroutine does wrong is thrown at that coroutine, where it touched the proxy.
     */
    public function testAnErrorInACoroutinesOwnAccessIsThrownThere(): void
    {
        $proxy = $this->proxy();

        $results = $this->fromCoroutines(static function () use ($proxy): string {
            /** @phpstan-ignore assign.propertyType */
            $proxy->name = [];

            return $proxy->describe();
        });

        foreach ($results as $result) {
            self::assertStringStartsWith('TypeError: Cannot assign array to property', $result);
        }

        self::assertSame(self::BUILT, $proxy->describe());
        self::assertSame(1, $this->builds);
    }

    public function testUsingItWhileItsFactoryRunsFails(): void
    {
        $proxy = null;
        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $proxy = $this->proxy(static function () use (&$proxy): void {
            self::assertInstanceOf(Service::class, $proxy);
            $proxy->describe();
        });

        $results = $this->fromCoroutines(static fn(): string => $proxy->describe());

        foreach ($results as $result) {
            self::assertStringStartsWith('LogicException: The lazy service of class "' . Service::class, $result);
        }

        self::assertTrue((new ReflectionClass(Service::class))->isUninitializedLazyObject($proxy));
    }

    /**
     * @param Closure(Service): void|null $beforeItIsBuilt
     */
    private function proxy(?Closure $beforeItIsBuilt = null): Service
    {
        $never = $this->swoole->waitGroup(1);

        $proxy = CoroutineSafeLazyProxy::create(
            Service::class,
            function () use ($never, $beforeItIsBuilt): Service {
                ++$this->builds;

                return new Service($never, $beforeItIsBuilt);
            },
        );
        self::assertInstanceOf(Service::class, $proxy);

        return $proxy;
    }

    /**
     * @param Closure(): string $touch
     * @return array<int, string> what each coroutine got, or the exception it got instead
     */
    private function fromCoroutines(Closure $touch): array
    {
        $results = [];
        $coroutines = [];

        for ($i = 0; $i < self::COROUTINES; ++$i) {
            // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
            $coroutines[] = static function () use ($touch, $i, &$results): void {
                try {
                    $results[$i] = $touch();
                } catch (Throwable $failure) {
                    $results[$i] = $failure::class . ': ' . $failure->getMessage();
                }
            };
        }

        CoroutinePool::fromCoroutines(...$coroutines)->run();
        ksort($results);

        return $results;
    }
}
