<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Doctrine;

use Assert\Assertion;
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

        $this->fixDebugDataHolderResetter($container);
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
     * The tag is the whole point and has to be added whatever else the log is tagged with, because
     * StatefulServicesPass calls reduceServiceResetters() right after the compile processors have run,
     * and that keeps only the services asking to be reset on each request. Everything else leaves
     * services_resetter - a kernel.reset tag included, which is how DoctrineBundle registers the log
     * from 2.14 on. Without this the log is emptied by nobody: measured at ~10 MiB/min in a worker,
     * until the PHP memory limit killed the process and its read models stopped updating with no
     * outward sign.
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
