<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Doctrine;

use Doctrine\Bundle\DoctrineBundle\ManagerConfigurator;
use Doctrine\Bundle\DoctrineBundle\Mapping\ClassMetadataFactory;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\Mapping\Driver\MappingDriverChain;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\ResetterBundle\DBAL\Connection\DBALPlatformAliveKeeper;
use SwooleBundle\ResetterBundle\DBAL\Connection\OptimizedDBALAliveKeeper;
use SwooleBundle\ResetterBundle\DBAL\Connection\PingingDBALAliveKeeper;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\CoroutinesRegistry;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\DBAL\CoroutinesOptimizedDBALAliveKeeper;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\DoctrineProcessor;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\Exception\ResetterBundleMissing;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\ServiceProxifier;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyGhostExample;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\NoAutowiring\ResetCountingRegistry;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter;

#[CoversClass(DoctrineProcessor::class)]
final class DoctrineProcessorTest extends TestCase
{
    private const string CONNECTION_SVC_ID = 'doctrine.dbal.default_connection';
    private const string ENTITY_MANAGER_SVC_ID = 'doctrine.orm.default_entity_manager';
    private const string ALIVE_KEEPER_SVC_ID = 'swoole_bundle_resetter.alive_keeper.dbal.default';

    /**
     * The resetter bundle's ping-interval decorator keeps the moment of the last ping in a plain int
     * property, which one shared keeper cannot do for a whole pool of connections without both mixing
     * their intervals up and being written from several coroutines at once.
     */
    public function testThePingIntervalDecoratorIsSwappedForItsCoroutineSafeCounterpart(): void
    {
        $container = $this->containerWithOneConnection();
        $container->register(self::ALIVE_KEEPER_SVC_ID, OptimizedDBALAliveKeeper::class)
            ->setArgument('$decorated', new Reference('inner_alive_keeper'))
            ->setArgument('$pingIntervalInSeconds', 30);

        $this->process($container);

        $aliveKeeperDef = $container->getDefinition(self::ALIVE_KEEPER_SVC_ID);

        self::assertSame(CoroutinesOptimizedDBALAliveKeeper::class, $aliveKeeperDef->getClass());
        self::assertSame(30, $aliveKeeperDef->getArgument('$pingIntervalInSeconds'));
        self::assertEquals(new Reference('inner_alive_keeper'), $aliveKeeperDef->getArgument('$decorated'));
    }

    /**
     * The decorator is only registered when a ping interval is configured; without one the plain,
     * always-pinging keeper stays in place untouched.
     */
    public function testAnAliveKeeperWithoutThePingIntervalDecoratorIsLeftAlone(): void
    {
        $container = $this->containerWithOneConnection();
        $container->register(self::ALIVE_KEEPER_SVC_ID, PingingDBALAliveKeeper::class);

        $this->process($container);

        self::assertSame(
            PingingDBALAliveKeeper::class,
            $container->getDefinition(self::ALIVE_KEEPER_SVC_ID)->getClass(),
        );
    }

    /**
     * The alive keeper of every connection is reached through the pool initializer the processor
     * registers for it, so the swap has to survive that wiring.
     */
    public function testTheSwappedKeeperIsTheOneEveryPooledConnectionIsInitializedWith(): void
    {
        $container = $this->containerWithOneConnection();
        $container->register(self::ALIVE_KEEPER_SVC_ID, OptimizedDBALAliveKeeper::class)
            ->setArgument('$decorated', new Reference('inner_alive_keeper'));

        $this->process($container);

        $connectionTag = $container->getDefinition(self::CONNECTION_SVC_ID)
            ->getTag('swoole_bundle.stateful_service');

        self::assertArrayHasKey('initializer', $connectionTag[0]);

        $initializerDef = $container->getDefinition($connectionTag[0]['initializer']);
        $keeperSvcId = (string) $initializerDef->getArgument(0);

        self::assertSame(self::ALIVE_KEEPER_SVC_ID, $keeperSvcId);
        self::assertSame(
            CoroutinesOptimizedDBALAliveKeeper::class,
            $container->getDefinition($keeperSvcId)->getClass(),
        );
    }

    /**
     * The registry's reset clears the entity managers without coroutines, and is dropped with them - so the entity
     * managers are listed themselves, or a loop in one coroutine keeps every entity it ever loaded.
     */
    public function testTheEntityManagersAreRegisteredWithTheResetterInPlaceOfTheRegistry(): void
    {
        $container = $this->containerWithOneConnection();
        $container->setParameter('doctrine.entity_managers', ['default' => self::ENTITY_MANAGER_SVC_ID]);
        $container->register('doctrine.orm.default_configuration', Configuration::class);
        $container->register('doctrine.orm.default_manager_configurator', ManagerConfigurator::class);
        $container->register(self::ENTITY_MANAGER_SVC_ID, EntityManager::class)
            ->setArguments([
                new Reference(self::CONNECTION_SVC_ID),
                new Reference('doctrine.orm.default_configuration'),
            ])
            ->setConfigurator([new Reference('doctrine.orm.default_manager_configurator'), 'configure']);
        $container->register('services_resetter', ServicesResetter::class)
            ->setArguments([
                new IteratorArgument(['doctrine' => new Reference('doctrine')]),
                ['doctrine' => ['reset']],
            ]);

        $this->process($container);

        $resetterDef = $container->getDefinition('services_resetter');
        /** @var IteratorArgument $resetters */
        $resetters = $resetterDef->getArgument(0);

        self::assertEquals(
            new Reference(self::ENTITY_MANAGER_SVC_ID),
            $resetters->getValues()[self::ENTITY_MANAGER_SVC_ID] ?? null,
        );
        self::assertSame(['clear'], $resetterDef->getArgument(1)[self::ENTITY_MANAGER_SVC_ID] ?? null);
    }

    /**
     * The tag is what pools the log, and a log that is not pooled is dropped from services_resetter again: it
     * would be emptied by nobody and grow for as long as the process lives - ~10 MiB/min in a worker.
     */
    public function testTheQueryLogAsksToBeResetOnEachRequestSoTheReducerKeepsIt(): void
    {
        $container = $this->containerWithOneConnection();
        $container->register('doctrine.debug_data_holder', LazyGhostExample::class);
        $container->register('services_resetter', ServicesResetter::class)
            ->setArguments([new IteratorArgument([]), []]);

        $this->process($container);

        self::assertSame(
            [['reset_on_each_request' => true]],
            $container->getDefinition('doctrine.debug_data_holder')
                ->getTag(ContainerConstants::TAG_STATEFUL_SERVICE),
        );
    }

    /**
     * The resetter still has to be told how to reset it, tag or no tag.
     */
    public function testTheQueryLogIsRegisteredWithTheResetterItsResetMethodIncluded(): void
    {
        $container = $this->containerWithOneConnection();
        $container->register('doctrine.debug_data_holder', LazyGhostExample::class);
        $container->register('services_resetter', ServicesResetter::class)
            ->setArguments([new IteratorArgument([]), []]);

        $this->process($container);

        $resetterDef = $container->getDefinition('services_resetter');
        /** @var IteratorArgument $resetters */
        $resetters = $resetterDef->getArgument(0);

        self::assertArrayHasKey('doctrine.debug_data_holder', $resetters->getValues());
        self::assertSame(['reset'], $resetterDef->getArgument(1)['doctrine.debug_data_holder']);
    }

    /**
     * DoctrineBundle tags the log kernel.reset itself from 2.14 on. It gets the bundle's tag all the same.
     */
    public function testAQueryLogAlreadyTaggedKernelResetStillAsksToBeResetOnEachRequest(): void
    {
        $container = $this->containerWithOneConnection();
        $container->register('doctrine.debug_data_holder', LazyGhostExample::class)
            ->addTag('kernel.reset', ['method' => 'reset']);
        $container->register('services_resetter', ServicesResetter::class)
            ->setArguments([new IteratorArgument([]), []]);

        $this->process($container);

        self::assertSame(
            [['reset_on_each_request' => true]],
            $container->getDefinition('doctrine.debug_data_holder')
                ->getTag(ContainerConstants::TAG_STATEFUL_SERVICE),
        );
    }

    /**
     * It is already in services_resetter in that case, so there is nothing for the processor to add.
     */
    public function testAQueryLogAlreadyTaggedKernelResetIsNotAddedToTheResetterTwice(): void
    {
        $container = $this->containerWithOneConnection();
        $container->register('doctrine.debug_data_holder', LazyGhostExample::class)
            ->addTag('kernel.reset', ['method' => 'reset']);
        $container->register('services_resetter', ServicesResetter::class)
            ->setArguments([new IteratorArgument([]), []]);

        $this->process($container);

        /** @var IteratorArgument $resetters */
        $resetters = $container->getDefinition('services_resetter')->getArgument(0);

        self::assertSame([], $resetters->getValues());
    }

    /**
     * Pooling is the tag's job, not the processor's. StatefulServicesPass proxifies tagged services
     * after the compile processors, with the reset method it reads back out of services_resetter -
     * whereas anything proxified from in here predates that map and could only be given a null
     * resetter, which ServicePoolContainer skips.
     */
    public function testTheProcessorLeavesProxifyingTheQueryLogToTheTag(): void
    {
        $container = $this->containerWithOneConnection();
        $container->register('doctrine.debug_data_holder', LazyGhostExample::class);
        $container->register('services_resetter', ServicesResetter::class)
            ->setArguments([new IteratorArgument([]), []]);

        $proxifier = $this->createMock(ServiceProxifier::class);
        $proxifier->expects(self::never())->method('proxifyService');

        new DoctrineProcessor()->process($container, $proxifier);
    }

    /**
     * Without the resetter bundle, Symfony would only report its alive keeper as a service it cannot find.
     */
    public function testTheResetterBundleMissingIsReportedAsSuch(): void
    {
        $container = $this->containerWithOneConnection();
        $container->removeDefinition(DBALPlatformAliveKeeper::class);

        $this->expectException(ResetterBundleMissing::class);
        $this->expectExceptionMessage('composer require swoole-bundle/resetter-bundle');

        $this->process($container);
    }

    public function testNothingIsAskedOfAnAppWithoutDoctrine(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);

        $this->process($container);

        self::assertFalse($container->hasDefinition('doctrine'));
    }

    /**
     * DoctrineBundle's registry finds the entity manager of a class by asking each manager's metadata factory,
     * which takes a pooled entity manager for the rest of the request. Symfony's EntityValueResolver asks about
     * every class-typed controller argument.
     */
    public function testDoctrineBundlesRegistryIsReplacedByOneThatAsksTheMappingDrivers(): void
    {
        $container = $this->containerWithOneEntityManager();

        $this->process($container);

        $registryDef = $container->getDefinition('doctrine');

        self::assertSame(CoroutinesRegistry::class, $registryDef->getClass());
        self::assertEquals(
            [['setMappingDrivers', [$this->mappingDrivers()]]],
            $registryDef->getMethodCalls(),
        );
    }

    public function testARegistryExtendingCoroutinesRegistryKeepsItsClassAndGetsTheMappingDrivers(): void
    {
        $container = $this->containerWithOneEntityManager();
        $container->getDefinition('doctrine')->setClass(ResetCountingRegistry::class);

        $this->process($container);

        $registryDef = $container->getDefinition('doctrine');

        self::assertSame(ResetCountingRegistry::class, $registryDef->getClass());
        self::assertEquals(
            [['setMappingDrivers', [$this->mappingDrivers()]]],
            $registryDef->getMethodCalls(),
        );
    }

    /**
     * DoctrineBundle decorates each mapping driver, which leaves the driver's id an alias. By now the references to
     * aliases are resolved and the private aliases are about to be removed, so a reference to the alias would
     * point at nothing.
     */
    public function testAMappingDriverBehindAnAliasIsReferencedByTheServiceTheAliasNames(): void
    {
        $container = $this->containerWithOneEntityManager();
        $container->removeDefinition('doctrine.orm.default_metadata_driver');
        $container->register('.doctrine.orm.default_metadata_driver', MappingDriverChain::class);
        $container->setAlias('doctrine.orm.default_metadata_driver', '.doctrine.orm.default_metadata_driver');

        $this->process($container);

        self::assertEquals(
            [[
                'setMappingDrivers',
                [new ServiceLocatorArgument(['default' => new Reference('.doctrine.orm.default_metadata_driver')])],
            ]],
            $container->getDefinition('doctrine')->getMethodCalls(),
        );
    }

    /**
     * A metadata factory of the application's own might decide otherwise than the mapping driver which classes are
     * entities. DoctrineBundle does not ask the driver then either.
     */
    public function testAMetadataFactoryOfTheApplicationsOwnKeepsDoctrineBundlesRegistry(): void
    {
        $container = $this->containerWithOneEntityManager();
        $container->getDefinition('doctrine.orm.default_configuration')
            ->removeMethodCall('setClassMetadataFactoryName')
            ->addMethodCall('setClassMetadataFactoryName', ['App\\Doctrine\\ClassMetadataFactory']);

        $this->process($container);

        $registryDef = $container->getDefinition('doctrine');

        self::assertSame('Doctrine\Bundle\DoctrineBundle\Registry', $registryDef->getClass());
        self::assertSame([], $registryDef->getMethodCalls());
    }

    /**
     * Replacing it would drop whatever the application's registry does.
     */
    public function testARegistryOfTheApplicationsOwnIsLeftAlone(): void
    {
        $container = $this->containerWithOneEntityManager();
        $container->getDefinition('doctrine')->setClass('App\\Doctrine\\Registry');

        $this->process($container);

        $registryDef = $container->getDefinition('doctrine');

        self::assertSame('App\\Doctrine\\Registry', $registryDef->getClass());
        self::assertSame([], $registryDef->getMethodCalls());
    }

    private function process(ContainerBuilder $container): void
    {
        // A double, not the real Proxifier: proxifying reads the class through z-engine, which
        // initializes once per PHP process and would settle that for every test running after this
        // one. What the processor does to the container is the whole subject here; that the proxy
        // itself works is what tests/Feature is for.
        new DoctrineProcessor()->process($container, $this->createStub(ServiceProxifier::class));
    }

    private function containerWithOneEntityManager(): ContainerBuilder
    {
        $container = $this->containerWithOneConnection();
        $container->setParameter('doctrine.entity_managers', ['default' => 'doctrine.orm.default_entity_manager']);
        $container->register('doctrine.orm.default_entity_manager', EntityManager::class)
            ->setArgument(0, new Reference(self::CONNECTION_SVC_ID))
            ->setConfigurator([new Reference('doctrine.orm.default_manager_configurator'), 'configure']);
        $container->register('doctrine.orm.default_configuration', Configuration::class)
            ->addMethodCall('setRepositoryFactory', [new Reference('doctrine.orm.container_repository_factory')])
            ->addMethodCall('setClassMetadataFactoryName', [ClassMetadataFactory::class]);
        $container->register('doctrine.orm.default_metadata_driver', MappingDriverChain::class);

        return $container;
    }

    private function mappingDrivers(): ServiceLocatorArgument
    {
        return new ServiceLocatorArgument(['default' => new Reference('doctrine.orm.default_metadata_driver')]);
    }

    private function containerWithOneConnection(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['DoctrineBundle' => 'Doctrine\Bundle\DoctrineBundle']);
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('doctrine.entity_managers', []);
        $container->setParameter('doctrine.connections', ['default' => self::CONNECTION_SVC_ID]);
        // only reached by the tests that get as far as proxifying something
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_MAX_SVC_INSTANCES, 20);

        $container->register('doctrine', 'Doctrine\Bundle\DoctrineBundle\Registry');
        $container->register(self::CONNECTION_SVC_ID, Connection::class);
        $container->register(self::CONNECTION_SVC_ID . '.event_manager', EventManager::class);
        $container->register('inner_alive_keeper', PingingDBALAliveKeeper::class);
        $container->register(DBALPlatformAliveKeeper::class, DBALPlatformAliveKeeper::class)
            ->setArgument(0, [])
            ->setArgument(1, ['default' => new Reference(self::ALIVE_KEEPER_SVC_ID)]);

        return $container;
    }
}
