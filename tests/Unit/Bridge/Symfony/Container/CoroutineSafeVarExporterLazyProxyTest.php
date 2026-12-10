<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\BlockingContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeVarExporterLazyProxy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\VarExporterLazyState;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Coroutine\CoroutinePool;
use SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost\Describable;
use SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost\Service;
use Symfony\Component\VarExporter\LazyObjectInterface;
use Symfony\Component\VarExporter\LazyProxyTrait;
use Symfony\Component\VarExporter\ProxyHelper;
use Throwable;

/**
 * A lazy proxy of var-exporter's touched by several coroutines at once, the first of them yielding in the
 * initializer. A proxy by interface, which Symfony generates the class of on every version.
 */
#[CoversClass(CoroutineSafeVarExporterLazyProxy::class)]
#[CoversClass(VarExporterLazyState::class)]
final class CoroutineSafeVarExporterLazyProxyTest extends TestCase
{
    private const int COROUTINES = 4;

    private const string BUILT = '[1,2,3] built secret id-1';

    private const string PROXY_CLASS = 'SwooleBundleTestDescribableProxy';

    private const string CLASS_PROXY_CLASS = 'SwooleBundleTestServiceProxy';

    private Swoole $swoole;

    private int $builds = 0;

    #[Override]
    protected function setUp(): void
    {
        if (!class_exists(self::PROXY_CLASS, false)) {
            // phpcs:ignore Squiz.PHP.Eval.Discouraged
            eval(sprintf(
                'class %s %s',
                self::PROXY_CLASS,
                ProxyHelper::generateLazyProxy(null, [new ReflectionClass(Describable::class)]),
            ));
        }

        $this->swoole = SystemSwooleFactory::newFactoryInstance()->newInstance();
        BlockingContainer::initializeMutex($this->swoole);
    }

    public function testTheInitializerIsNotCalledUntilTheProxyIsTouched(): void
    {
        $proxy = $this->proxy();

        self::assertFalse($proxy->isLazyObjectInitialized());
        self::assertSame(0, $this->builds);
    }

    /**
     * Without the bundle each coroutine calls the initializer, and goes on with an instance of its own.
     */
    public function testTheInitializerIsCalledOnceForEveryCoroutineTouchingTheProxy(): void
    {
        $proxy = $this->proxy();

        self::assertSame(
            array_fill(0, self::COROUTINES, self::BUILT),
            $this->fromCoroutines(static fn(): string => $proxy->describe()),
        );
        self::assertSame(1, $this->builds);
        self::assertTrue($proxy->isLazyObjectInitialized());
    }

    public function testEveryCoroutineGetsTheSameInstance(): void
    {
        $proxy = $this->proxy();
        $instances = [];

        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $this->fromCoroutines(static function () use ($proxy, &$instances): string {
            $instances[] = $proxy->initializeLazyObject();

            return '';
        });

        self::assertCount(self::COROUTINES, $instances);
        self::assertInstanceOf(Service::class, $instances[0]);

        foreach ($instances as $instance) {
            self::assertSame($instances[0], $instance);
        }

        self::assertSame($instances[0], $proxy->initializeLazyObject());
        self::assertSame(1, $this->builds);
    }

    /**
     * A proxy of a class - what a lazy service built by a factory is before PHP 8.4 - is initialized from
     * inside its magic getter when a public property is read, and PHP does not call the getter again for
     * that property while it runs.
     */
    public function testCoroutinesReadingAPublicPropertyOfAClassProxyAllWait(): void
    {
        if (!trait_exists(LazyProxyTrait::class)) {
            self::markTestSkipped('This var-exporter does not generate lazy proxies of classes.');
        }

        if (!class_exists(self::CLASS_PROXY_CLASS, false)) {
            // phpcs:ignore Squiz.PHP.Eval.Discouraged
            eval(sprintf(
                'class %s %s',
                self::CLASS_PROXY_CLASS,
                ProxyHelper::generateLazyProxy(new ReflectionClass(Service::class)),
            ));
        }

        $never = $this->swoole->waitGroup(1);
        $proxy = CoroutineSafeVarExporterLazyProxy::create(
            self::CLASS_PROXY_CLASS,
            function () use ($never): Service {
                ++$this->builds;

                return new Service($never);
            },
        );
        self::assertInstanceOf(Service::class, $proxy);

        self::assertSame(
            ['[1,2,3]', 'built', '[1,2,3]', 'built'],
            $this->fromCoroutines(
                static fn(int $coroutine): string => $coroutine % 2 === 0
                    ? (string) json_encode($proxy->items)
                    : (string) $proxy->name,
            ),
        );
        self::assertSame(1, $this->builds);
        self::assertSame(self::BUILT, $proxy->describe());
    }

    public function testAFailedInitializerIsCalledAgainByTheNextCoroutine(): void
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

    /**
     * var-exporter's own reset drops the instance, and the next coroutines build another, once.
     */
    public function testAProxyThatIsResetIsBuiltAgain(): void
    {
        $proxy = $this->proxy();
        $this->fromCoroutines(static fn(): string => $proxy->describe());
        $first = $proxy->initializeLazyObject();

        self::assertTrue($proxy->resetLazyObject());
        self::assertFalse($proxy->isLazyObjectInitialized());

        self::assertSame(
            array_fill(0, self::COROUTINES, self::BUILT),
            $this->fromCoroutines(static fn(): string => $proxy->describe()),
        );
        self::assertSame(2, $this->builds);
        self::assertNotSame($first, $proxy->initializeLazyObject());
    }

    /**
     * @param Closure(Service): void|null $beforeItIsBuilt
     */
    private function proxy(?Closure $beforeItIsBuilt = null): Describable&LazyObjectInterface
    {
        $never = $this->swoole->waitGroup(1);

        $proxy = CoroutineSafeVarExporterLazyProxy::create(
            self::PROXY_CLASS,
            function () use ($never, $beforeItIsBuilt): Service {
                ++$this->builds;

                return new Service($never, $beforeItIsBuilt);
            },
        );
        self::assertInstanceOf(Describable::class, $proxy);
        self::assertInstanceOf(LazyObjectInterface::class, $proxy);

        return $proxy;
    }

    /**
     * @param Closure(int): string $touch given the number of the coroutine it runs in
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
                    $results[$i] = $touch($i);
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
