<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServicesPass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\SimpleResetter;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestAppKernel;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyGhostExample;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use WeakMap;

/**
 * Every service `services_resetter` resets between requests is pooled per coroutine and reset with the
 * method Symfony would have called, whichever shape the installed Symfony writes the methods in.
 *
 * Symfony 8.2 changed that shape - a [method, optional, on_shutdown] triple for what used to be a name,
 * "?"-prefixed when optional - and started tagging services `kernel.reset` with methods it runs only on
 * shutdown: the event dispatcher's shutdown(), close() of the mailer and messenger transports, and more.
 * Those are no resetters, and their tag says nothing about the service being stateful.
 */
#[CoversClass(StatefulServicesPass::class)]
final class StatefulServicesPassTest extends TestCase
{
    /**
     * @return iterable<string, array{callable(ContainerBuilder): void}>
     */
    public static function provideServicesResetterShapes(): iterable
    {
        // What ResettableServicePass wrote up to Symfony 8.1
        yield 'Symfony 8.1' => [static function (ContainerBuilder $container): void {
            self::writeServicesResetter($container, [
                'app.resettable' => ['reset'],
                'app.optional' => ['?describe'],
                'app.optional_missing' => ['?missing'],
                'app.several' => ['describe', 'reset'],
            ]);
        }];

        // What it writes from Symfony 8.2 on
        yield 'Symfony 8.2' => [static function (ContainerBuilder $container): void {
            self::writeServicesResetter($container, [
                'app.resettable' => [['reset', false, null]],
                'app.optional' => [['describe', true, 'flag']],
                'app.optional_missing' => [['missing', true, null]],
                'app.several' => [['shutdown', false, 'only'], ['describe', false, null], ['reset', false, null]],
                'app.shutdown_only' => [['close', true, 'only']],
                'event_dispatcher' => [['shutdown', true, 'only']],
            ]);
        }];

        // Whatever the Symfony version installed right now writes
        yield 'the installed Symfony' => [static function (ContainerBuilder $container): void {
            $container->register('services_resetter', 'Symfony\Component\DependencyInjection\ServicesResetter')
                ->setArguments([new IteratorArgument([]), []]);
            // in the DependencyInjection component from Symfony 8.1 on, in HttpKernel before
            /** @var class-string<CompilerPassInterface> $passClass */
            $passClass = class_exists('Symfony\Component\DependencyInjection\Compiler\ResettableServicePass')
                ? 'Symfony\Component\DependencyInjection\Compiler\ResettableServicePass'
                : 'Symfony\Component\HttpKernel\DependencyInjection\ResettableServicePass';
            new $passClass()->process($container);
        }];
    }

    /**
     * @param callable(ContainerBuilder): void $writeServicesResetter
     */
    #[DataProvider('provideServicesResetterShapes')]
    public function testAServiceResetBetweenRequestsIsPooledWithTheMethodSymfonyResetsItWith(
        callable $writeServicesResetter,
    ): void {
        $container = $this->process($writeServicesResetter);

        self::assertSame('reset', $this->resetterOf($container, 'app.resettable'));
    }

    /**
     * @param callable(ContainerBuilder): void $writeServicesResetter
     */
    #[DataProvider('provideServicesResetterShapes')]
    public function testAnOptionalMethodIsTheResetterWhenTheServiceHasIt(callable $writeServicesResetter): void
    {
        $container = $this->process($writeServicesResetter);

        self::assertSame('describe', $this->resetterOf($container, 'app.optional'));
    }

    /**
     * @param callable(ContainerBuilder): void $writeServicesResetter
     */
    #[DataProvider('provideServicesResetterShapes')]
    public function testAnOptionalMethodTheServiceDoesNotHaveIsNoResetter(callable $writeServicesResetter): void
    {
        $container = $this->process($writeServicesResetter);

        self::assertTrue($this->isPooled($container, 'app.optional_missing'));
        self::assertNull($this->resetterOf($container, 'app.optional_missing'));
    }

    /**
     * @param callable(ContainerBuilder): void $writeServicesResetter
     */
    #[DataProvider('provideServicesResetterShapes')]
    public function testTheFirstMethodRunBetweenRequestsIsTheResetter(callable $writeServicesResetter): void
    {
        $container = $this->process($writeServicesResetter);

        self::assertSame('describe', $this->resetterOf($container, 'app.several'));
    }

    /**
     * Pooled, a service whose only method runs on shutdown would be closed after every request it served,
     * and the event dispatcher - pooled by EventDispatcherProcessor already - would be refused as pooled twice.
     *
     * @param callable(ContainerBuilder): void $writeServicesResetter
     */
    #[DataProvider('provideServicesResetterShapes')]
    public function testAServiceResetOnlyOnShutdownIsNotPooled(callable $writeServicesResetter): void
    {
        $container = $this->process($writeServicesResetter);

        self::assertFalse($this->isPooled($container, 'app.shutdown_only'));
        self::assertSame(LazyGhostExample::class, $container->getDefinition('app.shutdown_only')->getClass());
        // pooled once, by EventDispatcherProcessor, and without shutdown() for a resetter
        self::assertTrue($this->isPooled($container, 'event_dispatcher'));
        self::assertNull($this->resetterOf($container, 'event_dispatcher'));
    }

    /**
     * Symfony 8.2's profiler listener gets a lazy handle on the profiler, and a native lazy proxy cannot take
     * over the subclass the pool hands out.
     *
     * @param callable(ContainerBuilder): void $writeServicesResetter
     */
    #[DataProvider('provideServicesResetterShapes')]
    public function testALazyHandleOnAPooledServiceIsMadeEager(callable $writeServicesResetter): void
    {
        $container = $this->process($writeServicesResetter, static function (ContainerBuilder $container): void {
            $container->register('.lazy_handle', LazyGhostExample::class)
                ->setFactory('current')
                ->setArguments([[new Reference('app.resettable')]])
                ->setLazy(true);
            $container->register('.lazy_handle_on_something_else', LazyGhostExample::class)
                ->setFactory('current')
                ->setArguments([[new Reference('app.unpooled')]])
                ->setLazy(true);
            $container->register('app.unpooled', LazyGhostExample::class);
        });

        self::assertTrue($this->isPooled($container, 'app.resettable'));
        self::assertFalse($container->getDefinition('.lazy_handle')->isLazy());
        self::assertTrue($container->getDefinition('.lazy_handle_on_something_else')->isLazy());
    }

    /**
     * Only a lazy `current([service('x')])` handle on a service that was pooled is touched. Anything else lazy
     * and named `current` - a handle on something that is not a reference, or with no arguments to say what
     * it hands out - is somebody else's, and stays as it is.
     *
     * @param callable(ContainerBuilder): void $writeServicesResetter
     */
    #[DataProvider('provideServicesResetterShapes')]
    public function testALazyCurrentHandleThatIsNotOnAServiceIsLeftLazy(callable $writeServicesResetter): void
    {
        $container = $this->process($writeServicesResetter, static function (ContainerBuilder $container): void {
            $container->register('.lazy_on_a_value', LazyGhostExample::class)
                ->setFactory('current')
                ->setArguments([['just a value']])
                ->setLazy(true);
            $container->register('.lazy_without_arguments', LazyGhostExample::class)
                ->setFactory('current')
                ->setLazy(true);
            $container->register('.lazy_with_another_factory', LazyGhostExample::class)
                ->setFactory('reset')
                ->setArguments([[new Reference('app.resettable')]])
                ->setLazy(true);
            $container->register('.eager_on_a_pooled_service', LazyGhostExample::class)
                ->setFactory('current')
                ->setArguments([[new Reference('app.resettable')]]);
        });

        self::assertTrue($this->isPooled($container, 'app.resettable'));
        self::assertTrue($container->getDefinition('.lazy_on_a_value')->isLazy());
        self::assertTrue($container->getDefinition('.lazy_without_arguments')->isLazy());
        self::assertTrue($container->getDefinition('.lazy_with_another_factory')->isLazy());
        self::assertFalse($container->getDefinition('.eager_on_a_pooled_service')->isLazy());
    }

    /**
     * @return iterable<string, array{array<string, list<mixed>>}>
     */
    public static function provideResetMethodsOfAServiceResetOnEachRequest(): iterable
    {
        yield 'Symfony 8.1' => [['app.several' => ['describe', '?reset']]];
        yield 'Symfony 8.2' => [
            ['app.several' => [['describe', false, null], ['shutdown', false, 'only'], ['reset', true, 'flag']]],
        ];
    }

    /**
     * A pooled service reset on each request is reset by PooledServicesResetter, in the coroutine's own instance,
     * which runs the methods by name. It gets the names whichever shape Symfony wrote them in - a triple run as
     * a method name throws on every request - and none of the methods Symfony runs only on shutdown.
     *
     * @param array<string, list<mixed>> $resetMethods
     */
    #[DataProvider('provideResetMethodsOfAServiceResetOnEachRequest')]
    public function testAServiceResetOnEachRequestIsResetWhereAssignedWithItsMethodsByName(array $resetMethods): void
    {
        $container = $this->process(
            static function (ContainerBuilder $container) use ($resetMethods): void {
                self::writeServicesResetter($container, $resetMethods);
            },
            static function (ContainerBuilder $container): void {
                $container->getDefinition('app.several')
                    ->addTag(ContainerConstants::TAG_STATEFUL_SERVICE, ['reset_on_each_request' => true]);
            },
        );

        $pooled = $container->getDefinition('swoole_bundle.pooled_services_resetter')->getArgument(0);
        self::assertIsArray($pooled);
        self::assertCount(1, $pooled);
        self::assertEquals(
            [new Reference('app.several.swoole_coop.service_pool'), ['describe', '?reset']],
            $pooled[0],
        );
    }

    /**
     * A loop that stays in one coroutine gives nothing back to a pool until it ends, so services_resetter has to reach
     * every pooled service, whatever its tag says. A shared one that did not ask for it stays out: other coroutines
     * are using it.
     *
     * @param callable(ContainerBuilder): void $writeServicesResetter
     */
    #[DataProvider('provideServicesResetterShapes')]
    public function testEveryServicePooledWithAResetterIsResetWhereAssigned(callable $writeServicesResetter): void
    {
        $container = $this->process(
            $writeServicesResetter,
            static function (ContainerBuilder $container): void {
                $container->register('app.shared', LazyGhostExample::class)
                    ->addTag(ContainerConstants::TAG_SAFE_STATEFUL_SERVICE);
                $resetter = $container->getDefinition('services_resetter');
                $services = $resetter->getArgument(0);
                self::assertInstanceOf(IteratorArgument::class, $services);
                $services->setValues([...$services->getValues(), 'app.shared' => new Reference('app.shared')]);
                $resetter->setArgument(1, [...$resetter->getArgument(1), 'app.shared' => ['reset']]);
            },
        );

        $pooled = $container->getDefinition('swoole_bundle.pooled_services_resetter')->getArgument(0);
        self::assertIsArray($pooled);
        $poolIds = array_map(static fn(array $entry): string => (string) $entry[0], $pooled);

        self::assertContains('app.resettable.swoole_coop.service_pool', $poolIds);
        self::assertContains('app.optional.swoole_coop.service_pool', $poolIds);
        self::assertContains('app.several.swoole_coop.service_pool', $poolIds);
        self::assertSame(
            ['swoole_bundle.pooled_services_resetter' => ['reset']],
            $container->getDefinition('services_resetter')->getArgument(1),
        );
    }

    /**
     * Symfony 8.2 resets every instance of a non-shared service on each request - in any coroutine, while others use
     * theirs. With coroutines, none is tracked for reset, as before 8.2.
     */
    public function testNoInstanceOfANonSharedServiceIsTrackedForReset(): void
    {
        $container = $this->process(
            static function (ContainerBuilder $container): void {
                self::writeServicesResetter($container, ['app.resettable' => [['reset', false, null]]]);
                // what ResettableServicePass writes for a non-shared service tagged kernel.reset
                $container->register('app.non_shared', LazyGhostExample::class)
                    ->setShared(false)
                    ->addTag('kernel.reset', ['method' => 'reset'])
                    ->addTag('container.tracked_for_reset', ['method' => ['reset', false, null]]);
                $container->getDefinition('services_resetter')->setArgument(
                    2,
                    new Definition(WeakMap::class)->setFactory([new Reference('service_container'), 'getResetMap']),
                );
            },
        );

        self::assertFalse($container->getDefinition('app.non_shared')->hasTag('container.tracked_for_reset'));
        self::assertNull($container->getDefinition('services_resetter')->getArgument(2));
    }

    /**
     * Up to Symfony 8.1 the resetter has no third argument, and gets none.
     */
    public function testAResetterWithoutAResetMapIsLeftWithout(): void
    {
        $container = $this->process(
            static function (ContainerBuilder $container): void {
                self::writeServicesResetter($container, ['app.resettable' => ['reset']]);
            },
        );

        self::assertArrayNotHasKey(2, $container->getDefinition('services_resetter')->getArguments());
    }

    /**
     * @param array<string, list<mixed>> $resetMethods
     */
    private static function writeServicesResetter(ContainerBuilder $container, array $resetMethods): void
    {
        $services = [];

        foreach (array_keys($resetMethods) as $serviceId) {
            $services[$serviceId] = new Reference($serviceId, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        }

        $container->register('services_resetter', 'Symfony\Component\DependencyInjection\ServicesResetter')
            ->setArguments([new IteratorArgument($services), $resetMethods]);
    }

    /**
     * @param callable(ContainerBuilder): void $writeServicesResetter
     * @param (callable(ContainerBuilder): void)|null $customize
     */
    private function process(callable $writeServicesResetter, ?callable $customize = null): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.bundles', []);
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_ENABLED, true);
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_MAX_SVC_INSTANCES, 20);
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_STATEFUL_SERVICES, []);
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_COMPILE_PROCESSORS, []);
        $container->register('kernel', TestAppKernel::class);
        $container->register('kernel_proxy');
        $container->register(ServicePoolContainer::class, ServicePoolContainer::class);
        // pooled by EventDispatcherProcessor, and tagged like this by Symfony 8.2
        $container->register('event_dispatcher', EventDispatcher::class)
            ->addTag('kernel.reset', ['method' => 'shutdown', 'on_invalid' => 'ignore', 'on_shutdown' => 'only']);

        // the tags as Symfony 8.2 has them; up to 8.1 the shutdown-only one is not tagged at all
        $container->register('app.resettable', LazyGhostExample::class)
            ->addTag('kernel.reset', ['method' => 'reset']);
        $container->register('app.optional', LazyGhostExample::class)
            ->addTag('kernel.reset', ['method' => 'describe', 'on_invalid' => 'ignore', 'on_shutdown' => 'flag']);
        $container->register('app.optional_missing', LazyGhostExample::class)
            ->addTag('kernel.reset', ['method' => 'missing', 'on_invalid' => 'ignore']);
        // the shutdown-only method goes second: Symfony 8.1 knows no on_shutdown and would reset with it
        $container->register('app.several', LazyGhostExample::class)
            ->addTag('kernel.reset', ['method' => 'describe'])
            ->addTag('kernel.reset', ['method' => 'shutdown', 'on_shutdown' => 'only'])
            ->addTag('kernel.reset', ['method' => 'reset']);
        $container->register('app.shutdown_only', LazyGhostExample::class)
            ->addTag('kernel.reset', ['method' => 'close', 'on_invalid' => 'ignore', 'on_shutdown' => 'only']);

        $writeServicesResetter($container);

        if ($customize !== null) {
            $customize($container);
        }

        new StatefulServicesPass()->process($container);

        return $container;
    }

    private function isPooled(ContainerBuilder $container, string $serviceId): bool
    {
        return $this->poolEntryOf($container, $serviceId) !== null;
    }

    private function resetterOf(ContainerBuilder $container, string $serviceId): ?string
    {
        $entry = $this->poolEntryOf($container, $serviceId);
        self::assertNotNull($entry, sprintf('Service "%s" is not pooled.', $serviceId));

        if (!array_key_exists(1, $entry->getArguments())) {
            return null;
        }

        $resetter = $entry->getArgument(1);
        self::assertInstanceOf(Definition::class, $resetter);
        self::assertSame(SimpleResetter::class, $resetter->getClass());
        $method = $resetter->getArgument(0);
        self::assertIsString($method);

        return $method;
    }

    private function poolEntryOf(ContainerBuilder $container, string $serviceId): ?Definition
    {
        /** @var array<Definition> $entries */
        $entries = $container->getDefinition(ServicePoolContainer::class)->getArgument(0);
        $poolId = sprintf('%s.swoole_coop.service_pool', $serviceId);

        foreach ($entries as $entry) {
            $pool = $entry->getArgument(0);

            if ($pool instanceof Reference && (string) $pool === $poolId) {
                return $entry;
            }
        }

        return null;
    }
}
