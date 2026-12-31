<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Doctrine;

use Assert\Assertion;
use Doctrine\Bundle\DoctrineBundle\Mapping\ClassMetadataFactory;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\ORM\Mapping\ClassMetadataFactory as OrmClassMetadataFactory;
use SwooleBundle\ResetterBundle\DBAL\Connection\DBALPlatformAliveKeeper;
use SwooleBundle\ResetterBundle\DBAL\Connection\OptimizedDBALAliveKeeper;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\DBAL\ConnectionKeepAliveInitializer;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\DBAL\CoroutinesOptimizedDBALAliveKeeper;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\Exception\ResetterBundleMissing;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\ORM\EntityManagerResetter;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\ServiceProxifier;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use UnexpectedValueException;

final class DoctrineProcessor implements CompileProcessor
{
    /**
     * @param array{global_limit?: int, limits?: array<string, int>} $config
     */
    public function __construct(private array $config = []) {}

    public function process(ContainerBuilder $container, ServiceProxifier $proxifier): void
    {
        /** @var array<string,string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');

        if (!isset($bundles['DoctrineBundle'])) {
            return;
        }

        if (!$container->has(DBALPlatformAliveKeeper::class)) {
            throw ResetterBundleMissing::forCoroutines();
        }

        $doctrineDef = $container->findDefinition('doctrine');
        $doctrineDef->addTag(ContainerConstants::TAG_SAFE_STATEFUL_SERVICE);

        $entityManagers = $container->getParameter('doctrine.entity_managers');

        if (!is_array($entityManagers)) {
            throw new UnexpectedValueException('Cannot obtain array of entity managers.');
        }

        $connectionSvcIds = $container->getParameter('doctrine.connections');

        if (!is_array($connectionSvcIds)) {
            throw new UnexpectedValueException('Cannot obtain array of doctrine connections.');
        }

        $this->createEntityManagerResetterDefinition($container);
        $this->findManagersByMappingDriver($container, $doctrineDef, array_keys($entityManagers));
        $this->replaceOptimizedAliveKeepers($container);
        $this->prepareConnectionsForProxification($container, $connectionSvcIds);

        foreach ($entityManagers as $emName => $emSvcId) {
            $emDef = $container->findDefinition($emSvcId);
            $emDef->setLazy(false); // no need for another level of proxy wihich is technically lazy itself
            $tagParams = ['resetter' => EntityManagerResetter::class];
            $limit = $this->getLimitFromEntityManagerConnection($container, $emDef);

            if ($limit !== null) {
                $tagParams['limit'] = $limit;
            }

            $emDef->addTag(ContainerConstants::TAG_STATEFUL_SERVICE, $tagParams);
            $this->overrideEmConfigurator($container, $emDef);
            $this->decorateRepositoryFactory($container, $emName, $emSvcId);
        }

        $this->resetEntityManagersInPlaceOfRegistry($container, $entityManagers);
        $this->fixDebugDataHolderResetter($container);
    }

    /**
     * Has services_resetter clear the entity managers the calling coroutine holds.
     *
     * Without coroutines that is what the registry's reset does, but here the registry is shared: its reset would go
     * through every entity manager's proxy and take an instance of each out of its pool at the start of every
     * request, so StatefulServicesPass drops it from services_resetter. A loop that stays in one coroutine would then
     * keep every entity it ever loaded. Listed on their own, the entity managers are pooled services like any other:
     * PooledServicesResetter clears those the coroutine holds and takes none out of a pool.
     *
     * @param array<string> $entityManagers
     */
    private function resetEntityManagersInPlaceOfRegistry(ContainerBuilder $container, array $entityManagers): void
    {
        if (!$container->hasDefinition('services_resetter')) {
            return;
        }

        $resetterDef = $container->getDefinition('services_resetter');
        $resetters = $resetterDef->getArgument(0);
        $resetMethods = $resetterDef->getArgument(1);

        if (!$resetters instanceof IteratorArgument || !is_array($resetMethods) || !isset($resetMethods['doctrine'])) {
            return;
        }

        $resetterValues = $resetters->getValues();

        foreach ($entityManagers as $emSvcId) {
            $resetterValues[$emSvcId] = new Reference($emSvcId);
            $resetMethods[$emSvcId] = ['clear'];
        }

        $resetters->setValues($resetterValues);
        $resetterDef->setArgument(1, $resetMethods);
    }

    /**
     * Puts CoroutinesRegistry in place of DoctrineBundle's registry, so that finding the entity manager of a class
     * takes no entity manager from the pool. A registry of the application's own is left alone, unless it extends
     * CoroutinesRegistry: then it only gets the mapping drivers. A metadata factory of the application's own might
     * not ask the mapping driver which classes are entities, so with one nothing changes, as in DoctrineBundle.
     *
     * @param list<int|string> $entityManagerNames
     */
    private function findManagersByMappingDriver(
        ContainerBuilder $container,
        Definition $registryDef,
        array $entityManagerNames,
    ): void {
        $registryClass = $container->getParameterBag()->resolveValue($registryDef->getClass());
        $isDoctrineBundlesOwn = $registryClass === Registry::class;

        if (
            !$isDoctrineBundlesOwn
            && (!is_string($registryClass) || !is_a($registryClass, CoroutinesRegistry::class, true))
        ) {
            return;
        }

        $mappingDrivers = [];

        foreach ($entityManagerNames as $emName) {
            if (!$this->hasDoctrinesMetadataFactory($container, (string) $emName)) {
                return;
            }

            $driverSvcId = $this->resolveAlias($container, sprintf('doctrine.orm.%s_metadata_driver', $emName));

            if (!$container->hasDefinition($driverSvcId)) {
                return;
            }

            $mappingDrivers[$emName] = new Reference($driverSvcId);
        }

        if ($isDoctrineBundlesOwn) {
            $registryDef->setClass(CoroutinesRegistry::class);
        }

        $registryDef->addMethodCall('setMappingDrivers', [new ServiceLocatorArgument($mappingDrivers)]);
    }

    private function hasDoctrinesMetadataFactory(ContainerBuilder $container, string $emName): bool
    {
        $configurationSvcId = sprintf('doctrine.orm.%s_configuration', $emName);

        if (!$container->hasDefinition($configurationSvcId)) {
            return false;
        }

        foreach ($container->getDefinition($configurationSvcId)->getMethodCalls() as [$method, $arguments]) {
            if ($method !== 'setClassMetadataFactoryName') {
                continue;
            }

            $factoryClass = $container->getParameterBag()->resolveValue($arguments[0] ?? null);

            return in_array($factoryClass, [ClassMetadataFactory::class, OrmClassMetadataFactory::class], true);
        }

        return true;
    }

    /**
     * This runs after the references to aliases are resolved and before the private aliases are removed, so a
     * reference to an alias added now would point at nothing. DoctrineBundle decorates each mapping driver,
     * which turns the driver's id into such an alias.
     */
    private function resolveAlias(ContainerBuilder $container, string $svcId): string
    {
        while ($container->hasAlias($svcId)) {
            $svcId = (string) $container->getAlias($svcId);
        }

        return $svcId;
    }

    private function createEntityManagerResetterDefinition(ContainerBuilder $container): void
    {
        $resetterDef = new Definition(EntityManagerResetter::class);
        $resetterDef->setClass(EntityManagerResetter::class);
        $container->setDefinition(EntityManagerResetter::class, $resetterDef);
    }

    /**
     * Swaps the resetter bundle's ping-interval decorator for the coroutine-safe one.
     *
     * The resetter bundle registers one OptimizedDBALAliveKeeper per connection, each a ChildDefinition
     * of a shared abstract parent. This processor runs in the before-removing stage, so those children
     * have long been resolved into standalone definitions carrying the class themselves - hence going
     * over every definition instead of only re-classing the parent.
     */
    private function replaceOptimizedAliveKeepers(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $definition) {
            if ($definition->getClass() !== OptimizedDBALAliveKeeper::class) {
                continue;
            }

            $definition->setClass(CoroutinesOptimizedDBALAliveKeeper::class);
        }
    }

    private function overrideEmConfigurator(ContainerBuilder $container, Definition $emDef): void
    {
        $configuratorCallback = $emDef->getConfigurator();
        Assertion::isArray($configuratorCallback);
        Assertion::keyIsset($configuratorCallback, 0);
        /** @var Reference $configuratorRef */
        $configuratorRef = $configuratorCallback[0];
        $newConfiguratorDefSvcId = sprintf('%s.swoole_coop.blocking', (string) $configuratorRef);
        $newConfiguratorDef = new Definition(BlockingProxyFactoryOverridingManagerConfigurator::class);
        $newConfiguratorDef->setArgument(0, $configuratorRef);
        $newConfiguratorDef->setArgument(1, new Reference('swoole_bundle.unmanaged_factory_first_time.locking'));
        $container->setDefinition($newConfiguratorDefSvcId, $newConfiguratorDef);
        $emDef->setConfigurator([new Reference($newConfiguratorDefSvcId), 'configure']);
    }

    /**
     * @param array<string,string> $connectionSvcIds
     */
    private function prepareConnectionsForProxification(ContainerBuilder $container, array $connectionSvcIds): void
    {
        $dbalAliveKeeperDef = $container->findDefinition(DBALPlatformAliveKeeper::class);
        /** @var array<string, Reference> $aliveKeepers */
        $aliveKeepers = $dbalAliveKeeperDef->getArgument(1);
        $dbalAliveKeeperDef->setArgument(1, []);

        foreach ($connectionSvcIds as $connectionName => $connectionSvcId) {
            $limit = $this->getConnectionLimit($connectionName);

            if (!$limit) {
                $limit = $this->getGlobalConnectionLimit();
            }

            $connectionDef = $container->findDefinition($connectionSvcId);
            $tagParams = [];

            if ($limit) {
                $tagParams['limit'] = $limit;
            }

            if (isset($aliveKeepers[$connectionName])) {
                $tagParams['initializer'] = $this->tryToCreateKeepAliveInitializer(
                    $container,
                    $connectionName,
                    $aliveKeepers[$connectionName]
                );
            }

            $connectionDef->addTag(ContainerConstants::TAG_STATEFUL_SERVICE, $tagParams);
            $connectionEventManagerSvcId = sprintf('doctrine.dbal.%s_connection.event_manager', $connectionName);
            $connectionEventManagerDef = $container->findDefinition($connectionEventManagerSvcId);
            $connectionEventManagerDef->addTag(ContainerConstants::TAG_STATEFUL_SERVICE, ['limit' => $limit]);
        }
    }

    private function getLimitFromEntityManagerConnection(ContainerBuilder $container, Definition $emDef): ?int
    {
        $connRef = $emDef->getArgument(0);
        Assertion::isInstanceOf($connRef, Reference::class);
        $connDef = $container->findDefinition((string) $connRef);
        $statefulSvcTag = $connDef->getTag(ContainerConstants::TAG_STATEFUL_SERVICE);

        return $statefulSvcTag && isset($statefulSvcTag[0]['limit']) ? $statefulSvcTag[0]['limit'] : null;
    }

    /**
     * Keeps Doctrine's query log where something will empty it.
     *
     * With profiling on, BacktraceDebugDataHolder keeps every query it has seen plus a full
     * debug_backtrace() with each of them, and only reset() empties it.
     *
     * The tag is what pools it, whatever else the log is tagged with, and StatefulServicesPass keeps a pooled
     * service in services_resetter. A log nobody empties grows by ~10 MiB/min in a worker, until the PHP memory
     * limit kills the process.
     *
     * What follows the tag is only for the older shape, where the log carries no kernel.reset tag and
     * so is not in services_resetter to begin with. There is nothing to add when it already is.
     *
     * Pooling it is left to the tag rather than proxified here. StatefulServicesPass proxifies every
     * tagged service after the compile processors have run, and it does so with the reset method it
     * reads back out of services_resetter - which is the entry the block below has just written.
     * Proxifying from in here would happen before that map exists, so the pool entry could only be
     * given a null resetter, and a pool entry without one is skipped by ServicePoolContainer entirely.
     */
    private function fixDebugDataHolderResetter(ContainerBuilder $container): void
    {
        if (!$container->has('doctrine.debug_data_holder')) {
            return;
        }

        $dataHolderDef = $container->findDefinition('doctrine.debug_data_holder');
        $dataHolderDef->addTag(ContainerConstants::TAG_STATEFUL_SERVICE, ['reset_on_each_request' => true]);

        if ($dataHolderDef->hasTag('kernel.reset')) {
            return;
        }

        $resetterDef = $container->findDefinition('services_resetter');

        if ($resetterDef->hasTag('kernel.reset')) {
            return;
        }

        /** @var IteratorArgument $resetters */
        $resetters = $resetterDef->getArgument(0);
        $resetterValues = $resetters->getValues();
        $resetterValues['doctrine.debug_data_holder'] = new Reference('doctrine.debug_data_holder');
        $resetters->setValues($resetterValues);
        /** @var array{string, mixed} $resetMethods */
        $resetMethods = $resetterDef->getArgument(1);
        $resetMethods['doctrine.debug_data_holder'] = ['reset'];
        $resetterDef->setArgument(1, $resetMethods);
    }

    private function decorateRepositoryFactory(ContainerBuilder $container, string $emName, string $emSvcId): void
    {
        $configuratorSvcId = sprintf('doctrine.orm.%s_configuration', $emName);
        $configuratorDef = $container->findDefinition($configuratorSvcId);

        $newRepoFactorySvcId = sprintf('%s.%s', ServicePooledRepositoryFactory::class, $emName);
        $repoFactoryDef = new Definition(ServicePooledRepositoryFactory::class);
        $container->setDefinition($newRepoFactorySvcId, $repoFactoryDef);

        $methodCalls = $configuratorDef->getMethodCalls();

        foreach ($methodCalls as $index => $methodCall) {
            if ($methodCall[0] !== 'setRepositoryFactory') {
                continue;
            }

            $originalFactorySvcId = (string) $methodCall[1][0];
            $repoFactoryDef->setArgument(0, new Reference($originalFactorySvcId));
            $repoFactoryDef->setArgument(1, new Reference($emSvcId));
            $methodCall[1] = [0 => new Reference($newRepoFactorySvcId)];
            $methodCalls[$index] = $methodCall;

            break;
        }
        $configuratorDef->setMethodCalls($methodCalls);
    }

    private function getGlobalConnectionLimit(): ?int
    {
        if (!isset($this->config['global_limit'])) {
            return null;
        }

        return $this->config['global_limit'];
    }

    private function getConnectionLimit(string $connectionName): ?int
    {
        if (!isset($this->config['limits'])) {
            return null;
        }

        if (!isset($this->config['limits'][$connectionName])) {
            return null;
        }

        return (int) $this->config['limits'][$connectionName];
    }

    private function tryToCreateKeepAliveInitializer(
        ContainerBuilder $container,
        string $connectionName,
        Reference $aliveKeeperRef,
    ): string {
        $resetterSvcId = sprintf(
            'swoole_bundle.coroutines_support.doctrine.connection_initializer.%s',
            $connectionName,
        );
        $resetterDef = new Definition();
        $resetterDef->setClass(ConnectionKeepAliveInitializer::class);
        $resetterDef->setArgument(0, $aliveKeeperRef);
        $resetterDef->setArgument(1, $connectionName);
        $container->setDefinition($resetterSvcId, $resetterDef);

        return $resetterSvcId;
    }
}
