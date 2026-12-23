<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ConcurrentConsumeMessagesCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ConcurrentWorkerFactory;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;

/**
 * Swaps Symfony's `messenger:consume` for one whose `--concurrency` handles messages in coroutines.
 *
 * Only the class is replaced, and one method call added; the arguments and the tags stay what MessengerPass made of
 * them. It has to run after that pass, which fills in the bus and the names of the receivers.
 *
 * Nothing is swapped below Symfony 8.2, which brought `--concurrency`.
 *
 * @see ConcurrentConsumeMessagesCommand for when the command itself falls back to Symfony's
 */
final class ConcurrentMessengerConsumerPass implements CompilerPassInterface
{
    private const string SERVICE_ID = 'console.command.messenger_consume_messages';

    /**
     * The arguments of the factory that are also the command's, and where they are among the command's.
     */
    private const array SHARED_ARGUMENTS = [
        '$routableBus' => 0,
        '$receiverLocator' => 1,
        '$eventDispatcher' => 2,
        '$logger' => 3,
        '$receiverNames' => 4,
        '$resetServicesListener' => 5,
        '$rateLimiterLocator' => 7,
        '$cooldownStrategyLocator' => 10,
    ];

    public function process(ContainerBuilder $container): void
    {
        if (
            !$this->areCoroutinesEnabled($container)
            || !class_exists(ParallelExecutionStrategy::class)
            || !$container->hasDefinition(self::SERVICE_ID)
        ) {
            return;
        }

        $definition = $container->getDefinition(self::SERVICE_ID);

        // somebody else's command keeps its place, and whatever it does
        if ($definition->getClass() !== ConsumeMessagesCommand::class) {
            return;
        }

        $factory = new Definition(ConcurrentWorkerFactory::class)
            ->setArgument('$servicePools', new Reference(ServicePoolContainer::class));

        foreach (self::SHARED_ARGUMENTS as $name => $index) {
            $factory->setArgument($name, $definition->getArgument($index));
        }

        $container->setDefinition(ConcurrentWorkerFactory::class, $factory);
        $definition->setClass(ConcurrentConsumeMessagesCommand::class)
            ->addMethodCall('setConcurrentWorkerFactory', [
                new Reference(ConcurrentWorkerFactory::class),
                new Reference(Swoole::class),
            ]);
    }

    private function areCoroutinesEnabled(ContainerBuilder $container): bool
    {
        return $container->hasParameter(ContainerConstants::PARAM_COROUTINES_ENABLED)
            && $container->getParameter(ContainerConstants::PARAM_COROUTINES_ENABLED) === true;
    }
}
