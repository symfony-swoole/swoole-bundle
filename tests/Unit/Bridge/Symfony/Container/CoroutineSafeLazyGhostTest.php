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
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\BlockingContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeLazyGhost;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\LazyGhostMemory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder\LazyGhostCodeRewriter;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Coroutine\CoroutinePool;
use SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost\Service;
use Throwable;

/**
 * A lazy ghost touched by several coroutines at once, the first of them yielding in the constructor.
 */
#[CoversClass(CoroutineSafeLazyGhost::class)]
#[CoversClass(LazyGhostMemory::class)]
#[CoversClass(LazyGhostCodeRewriter::class)]
#[RequiresPhp('>= 8.4.0')]
final class CoroutineSafeLazyGhostTest extends TestCase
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

    public function testTheGhostIsNotBuiltUntilItIsTouched(): void
    {
        $ghost = $this->ghost();

        self::assertTrue((new ReflectionClass(Service::class))->isUninitializedLazyObject($ghost));
        self::assertSame(0, $this->builds);
    }

    public function testEveryCoroutineSeesItWholeAndItIsBuiltOnce(): void
    {
        $ghost = $this->ghost();

        self::assertSame(
            array_fill(0, self::COROUTINES, self::BUILT),
            $this->fromCoroutines(static fn(): string => $ghost->describe()),
        );
        self::assertSame(1, $this->builds);
    }

    public function testACoroutineReadingAPropertyWaitsForItAsWell(): void
    {
        $ghost = $this->ghost();

        // a property with a default value is what a half-built ghost of PHP's own answers with its default
        self::assertSame(
            array_fill(0, self::COROUTINES, '[1,2,3] built'),
            $this->fromCoroutines(static fn(): string => json_encode($ghost->items) . ' ' . $ghost->name),
        );
    }

    public function testItIsAPlainObjectOnceItIsBuilt(): void
    {
        $ghost = $this->ghost();
        $this->fromCoroutines(static fn(): string => $ghost->describe());
        $reflector = new ReflectionClass(Service::class);

        self::assertFalse($reflector->isUninitializedLazyObject($ghost));
        self::assertNull($reflector->getLazyInitializer($ghost));
        self::assertSame(self::BUILT, $ghost->describe());
    }

    /**
     * As with a ghost of PHP's own: the coroutine whose construction failed gets the exception, the ghost is
     * lazy again, and the next coroutine builds it.
     */
    public function testAFailedConstructionIsTriedAgainByTheNextCoroutine(): void
    {
        $attempts = 0;
        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $ghost = $this->ghost(static function () use (&$attempts): void {
            ++$attempts;

            if ($attempts === 1) {
                throw new RuntimeException('the first construction fails');
            }
        });

        $results = $this->fromCoroutines(static fn(): string => $ghost->describe());

        self::assertSame(RuntimeException::class . ': the first construction fails', $results[0]);
        self::assertSame(array_fill(1, self::COROUTINES - 1, self::BUILT), array_slice($results, 1, null, true));
        self::assertSame(2, $this->builds);
        // the instance the failed construction ran on is gone without its destructor having run
        self::assertSame(0, Service::$destructed);
    }

    public function testAConstructionThatAlwaysFailsLeavesTheGhostLazy(): void
    {
        $ghost = $this->ghost(static function (): void {
            throw new RuntimeException('never built');
        });

        self::assertSame(
            array_fill(0, self::COROUTINES, RuntimeException::class . ': never built'),
            $this->fromCoroutines(static fn(): string => $ghost->describe()),
        );
        self::assertTrue((new ReflectionClass(Service::class))->isUninitializedLazyObject($ghost));
        self::assertSame(self::COROUTINES, $this->builds);
    }

    /**
     * What a waiting coroutine does wrong is thrown at that coroutine, where it touched the ghost.
     */
    public function testAnErrorInACoroutinesOwnAccessIsThrownThere(): void
    {
        $ghost = $this->ghost();

        $results = $this->fromCoroutines(static function () use ($ghost): string {
            /** @phpstan-ignore assign.propertyType */
            $ghost->name = [];

            return $ghost->describe();
        });

        foreach ($results as $result) {
            self::assertStringStartsWith('TypeError: Cannot assign array to property', $result);
        }

        self::assertSame(self::BUILT, $ghost->describe());
    }

    public function testTheInstanceTheConstructorRanOnGoesWithoutItsDestructor(): void
    {
        $ghost = $this->ghost();
        $this->fromCoroutines(static fn(): string => $ghost->describe());

        self::assertSame(0, Service::$destructed);

        unset($ghost);

        self::assertSame(1, Service::$destructed);
    }

    /**
     * The constructor runs on another instance than the ghost. One that kept `$this` holds a proxy of the
     * ghost afterwards: not the same object, the same service.
     */
    public function testAnInstanceTheConstructorKeptIsTheSameServiceAsTheGhost(): void
    {
        $ghost = $this->ghost(keepThis: true);
        $this->fromCoroutines(static fn(): string => $ghost->describe());

        self::assertCount(1, Service::$registered);
        $kept = Service::$registered[0];
        self::assertInstanceOf(Service::class, $kept);
        self::assertNotSame($ghost, $kept);

        $ghost->rename('renamed through the ghost');
        self::assertSame('renamed through the ghost', $kept->name);
        self::assertNotNull($ghost->callback);
        self::assertSame('renamed through the ghost', ($ghost->callback)());

        $kept->rename('renamed through the kept one');
        self::assertSame('renamed through the kept one', $ghost->name);
    }

    public function testSymfonysGeneratedGhostIsRewritten(): void
    {
        $initializer = 'static function ($proxy) use ($container) { static::do($container, $proxy); }';
        $generated = "return \$container->privates['foo'] = new \\ReflectionClass('App\\Foo')"
            . '->newLazyGhost(' . $initializer . ');';

        $rewritten = LazyGhostCodeRewriter::rewrite($generated);

        self::assertSame(
            "return \$container->privates['foo'] = \\" . CoroutineSafeLazyGhost::class
                . "::create('App\\Foo', " . $initializer . ');',
            $rewritten,
        );
        self::assertTrue(LazyGhostCodeRewriter::isRewritten($rewritten));
        self::assertFalse(LazyGhostCodeRewriter::isRewritten($generated));
    }

    public function testALazyProxyOfAFactoryIsLeftAlone(): void
    {
        $generated = "return \$container->privates['foo'] = new \\ReflectionClass('App\\Foo')"
            . '->newLazyProxy(static fn () => static::do($container, false));';

        self::assertSame($generated, LazyGhostCodeRewriter::rewrite($generated));
    }

    /**
     * @param Closure(Service): void|null $beforeItIsBuilt
     */
    private function ghost(?Closure $beforeItIsBuilt = null, bool $keepThis = false): Service
    {
        $never = $this->swoole->waitGroup(1);

        $ghost = CoroutineSafeLazyGhost::create(
            Service::class,
            function (Service $service) use ($never, $beforeItIsBuilt, $keepThis): void {
                ++$this->builds;
                $service->__construct($never, $beforeItIsBuilt, $keepThis);
            },
        );
        self::assertInstanceOf(Service::class, $ghost);

        return $ghost;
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
