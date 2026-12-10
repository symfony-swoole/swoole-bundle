<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\CommonSwoole\SystemSwooleFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\BlockingContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeVarExporterLazyGhost;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\LazyObjectMemory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\VarExporterLazyState;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Coroutine\CoroutinePool;
use SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost\ReadonlySelfBoundService;
use SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost\SelfBoundService;
use SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost\Service;
use Symfony\Component\VarExporter\LazyObjectInterface;
use Symfony\Component\VarExporter\ProxyHelper;
use Throwable;

/**
 * A lazy ghost of var-exporter's touched by several coroutines at once, the first of them yielding in the
 * constructor. Symfony generates such ghosts up to 7.4, which is where this runs.
 */
#[CoversClass(CoroutineSafeVarExporterLazyGhost::class)]
#[CoversClass(LazyObjectMemory::class)]
#[CoversClass(VarExporterLazyState::class)]
final class CoroutineSafeVarExporterLazyGhostTest extends TestCase
{
    private const int COROUTINES = 4;

    private const string BUILT = '[1,2,3] built secret id-1';

    private const string GHOST_CLASS = 'SwooleBundleTestServiceGhost';

    private Swoole $swoole;

    private int $builds = 0;

    #[Override]
    protected function setUp(): void
    {
        if (!method_exists(ProxyHelper::class, 'generateLazyGhost')) {
            self::markTestSkipped('This var-exporter does not generate lazy ghosts.');
        }

        if (!class_exists(self::GHOST_CLASS, false)) {
            // phpcs:ignore Squiz.PHP.Eval.Discouraged
            eval(sprintf(
                'class %s %s',
                self::GHOST_CLASS,
                ProxyHelper::generateLazyGhost(new ReflectionClass(Service::class)),
            ));
        }

        $this->swoole = SystemSwooleFactory::newFactoryInstance()->newInstance();
        BlockingContainer::initializeMutex($this->swoole);
        Service::$destructed = 0;
        Service::$registered = [];
    }

    public function testTheGhostIsNotBuiltUntilItIsTouched(): void
    {
        $ghost = $this->ghost();

        self::assertFalse($ghost->isLazyObjectInitialized());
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
        self::assertTrue($ghost->isLazyObjectInitialized());
    }

    public function testACoroutineReadingAPropertyWaitsForItAsWell(): void
    {
        $ghost = $this->ghost();

        // a property with a default value is what a half-built ghost of var-exporter's answers with its default
        self::assertSame(
            array_fill(0, self::COROUTINES, '[1,2,3] built'),
            $this->fromCoroutines(static fn(): string => json_encode($ghost->items) . ' ' . $ghost->name),
        );
        self::assertSame(1, $this->builds);
    }

    /**
     * Each coroutine is inside the ghost's magic getter for another property, some for the same one: PHP
     * keeps a guard per property then, and every one of them has to be let through to wait.
     */
    public function testCoroutinesReadingDifferentPropertiesAllWait(): void
    {
        $ghost = $this->ghost();

        self::assertSame(
            ['[1,2,3]', 'built', 'id-1', '[1,2,3]'],
            $this->fromCoroutines(static fn(int $coroutine): string => match ($coroutine) {
                1 => (string) $ghost->name,
                2 => $ghost->id,
                default => (string) json_encode($ghost->items),
            }),
        );
        self::assertSame(1, $this->builds);
        // and the getter is itself again afterwards: a property that is not there is still its to answer
        self::assertSame(self::BUILT, $ghost->describe());
    }

    public function testACoroutineComingWhenItIsBuiltDoesNotBuildItAgain(): void
    {
        $ghost = $this->ghost();
        $this->fromCoroutines(static fn(): string => $ghost->describe());

        $results = $this->fromCoroutines(static function () use ($ghost): string {
            $ghost->initializeLazyObject();

            return json_encode($ghost->items) . ' ' . $ghost->describe();
        });

        self::assertSame(array_fill(0, self::COROUTINES, '[1,2,3] ' . self::BUILT), $results);
        self::assertSame(1, $this->builds);
    }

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
        self::assertFalse($ghost->isLazyObjectInitialized());
        self::assertSame(self::COROUTINES, $this->builds);
    }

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
        self::assertSame(1, $this->builds);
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
     * The constructor runs on another instance than the ghost. One that kept `$this` holds an object whose
     * properties are references to the ghost's: not the same object, the same state.
     */
    public function testAnInstanceTheConstructorKeptSharesItsStateWithTheGhost(): void
    {
        $ghost = $this->ghost(keepThis: true);
        $this->fromCoroutines(static fn(): string => $ghost->describe());

        self::assertCount(1, Service::$registered);
        $kept = Service::$registered[0];
        self::assertInstanceOf(Service::class, $kept);
        self::assertNotSame($ghost, $kept);
        self::assertSame(self::BUILT, $kept->describe());

        $ghost->rename('renamed through the ghost');
        self::assertSame('renamed through the ghost', $kept->name);
        self::assertNotNull($ghost->callback);
        self::assertSame('renamed through the ghost', ($ghost->callback)());

        $kept->rename('renamed through the kept one');
        self::assertSame('renamed through the kept one', $ghost->name);
    }

    /**
     * The closure is bound to the instance the constructor ran on, whose properties the ghost has taken. It
     * is the one reference to that instance, which is enough for it to be given the ghost's state.
     *
     * @param class-string<ReadonlySelfBoundService|SelfBoundService> $class
     */
    #[DataProvider('servicesKeepingThemselvesInAClosureOfTheirOwn')]
    public function testAClosureTheConstructorKeptInTheServiceItselfReadsTheBuiltService(string $class): void
    {
        $reflector = new ReflectionClass($class);
        $ghostClass = 'SwooleBundleTest' . $reflector->getShortName() . 'Ghost';

        if (!class_exists($ghostClass, false)) {
            // phpcs:ignore Squiz.PHP.Eval.Discouraged
            eval(sprintf(
                '%sclass %s %s',
                $reflector->isReadOnly() ? 'readonly ' : '',
                $ghostClass,
                ProxyHelper::generateLazyGhost($reflector),
            ));
        }

        $ghost = CoroutineSafeVarExporterLazyGhost::create($ghostClass, static function (object $instance): void {
            self::assertTrue(method_exists($instance, '__construct'));
            $instance->__construct('ghost', '!');
        });
        self::assertInstanceOf($class, $ghost);

        self::assertSame(
            array_fill(0, self::COROUTINES, 'hello ghost!'),
            $this->fromCoroutines(static fn(): string => $ghost->greet()),
        );

        if (!$ghost instanceof SelfBoundService) {
            return;
        }

        $ghost->rename('renamed ghost');
        self::assertSame('hello renamed ghost!', $ghost->greet());
    }

    /**
     * @return iterable<string, array{class-string<ReadonlySelfBoundService|SelfBoundService>}>
     */
    public static function servicesKeepingThemselvesInAClosureOfTheirOwn(): iterable
    {
        yield 'a class' => [SelfBoundService::class];
        yield 'a readonly class' => [ReadonlySelfBoundService::class];
    }

    public function testUsingItWhileItIsBeingConstructedFails(): void
    {
        $ghost = null;
        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $ghost = $this->ghost(static function () use (&$ghost): void {
            self::assertInstanceOf(Service::class, $ghost);
            $ghost->describe();
        });

        $results = $this->fromCoroutines(static fn(): string => $ghost->describe());

        foreach ($results as $result) {
            self::assertStringStartsWith('LogicException: The lazy service of class "' . Service::class, $result);
        }

        self::assertFalse($ghost->isLazyObjectInitialized());
    }

    /**
     * var-exporter's own reset makes it lazy again, and the next coroutines build it again, once.
     */
    public function testAGhostThatIsResetIsBuiltAgain(): void
    {
        $ghost = $this->ghost();
        $this->fromCoroutines(static fn(): string => $ghost->describe());

        self::assertTrue($ghost->resetLazyObject());
        self::assertFalse($ghost->isLazyObjectInitialized());

        self::assertSame(
            array_fill(0, self::COROUTINES, self::BUILT),
            $this->fromCoroutines(static fn(): string => $ghost->describe()),
        );
        self::assertSame(2, $this->builds);
    }

    /**
     * @param Closure(Service): void|null $beforeItIsBuilt
     */
    private function ghost(?Closure $beforeItIsBuilt = null, bool $keepThis = false): Service&LazyObjectInterface
    {
        $never = $this->swoole->waitGroup(1);

        $ghost = CoroutineSafeVarExporterLazyGhost::create(
            self::GHOST_CLASS,
            function (Service $service) use ($never, $beforeItIsBuilt, $keepThis): void {
                ++$this->builds;
                $service->__construct($never, $beforeItIsBuilt, $keepThis);
            },
        );
        self::assertInstanceOf(Service::class, $ghost);
        self::assertInstanceOf(LazyObjectInterface::class, $ghost);

        return $ghost;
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
