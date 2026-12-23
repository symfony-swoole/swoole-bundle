<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\ConcurrentMessengerConsumerPass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ConcurrentConsumeMessagesCommand;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\ConcurrentWorkerFactory;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;

#[CoversClass(ConcurrentMessengerConsumerPass::class)]
final class ConcurrentMessengerConsumerPassTest extends TestCase
{
    private const string SERVICE_ID = 'console.command.messenger_consume_messages';

    public function testTheCommandIsSwappedAndTheFactoryGetsWhatItWasGiven(): void
    {
        if (!class_exists(ParallelExecutionStrategy::class)) {
            self::markTestSkipped('messenger:consume takes --concurrency from Symfony 8.2 on.');
        }

        $container = $this->containerWithSymfonysCommand();
        $arguments = $container->getDefinition(self::SERVICE_ID)->getArguments();

        new ConcurrentMessengerConsumerPass()->process($container);

        $command = $container->getDefinition(self::SERVICE_ID);
        self::assertSame(ConcurrentConsumeMessagesCommand::class, $command->getClass());
        self::assertSame($arguments, $command->getArguments());
        self::assertEquals(
            [['setConcurrentWorkerFactory', [
                new Reference(ConcurrentWorkerFactory::class),
                new Reference(Swoole::class),
            ]]],
            $command->getMethodCalls(),
        );
        self::assertTrue($command->hasTag('console.command'));

        $factory = $container->getDefinition(ConcurrentWorkerFactory::class);
        self::assertEquals(new Reference('bus'), $factory->getArgument('$routableBus'));
        self::assertSame(['queue'], $factory->getArgument('$receiverNames'));
        self::assertEquals(new Reference('rate_limiters'), $factory->getArgument('$rateLimiterLocator'));
        self::assertEquals(new Reference('cooldowns'), $factory->getArgument('$cooldownStrategyLocator'));
    }

    public function testNothingIsSwappedBelowSymfony82(): void
    {
        if (class_exists(ParallelExecutionStrategy::class)) {
            self::markTestSkipped('This Symfony has --concurrency.');
        }

        $this->assertLeftAlone($this->containerWithSymfonysCommand());
    }

    public function testTheCommandIsLeftAloneWithoutCoroutines(): void
    {
        $container = $this->containerWithSymfonysCommand();
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_ENABLED, false);

        $this->assertLeftAlone($container);
    }

    public function testACommandReplacedBySomebodyElseIsNotOverwritten(): void
    {
        $container = $this->containerWithSymfonysCommand();
        $container->getDefinition(self::SERVICE_ID)->setClass('App\OwnConsumeCommand');

        $this->assertLeftAlone($container, 'App\OwnConsumeCommand');
    }

    public function testAContainerWithoutMessengerIsLeftAlone(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_ENABLED, true);

        new ConcurrentMessengerConsumerPass()->process($container);

        self::assertFalse($container->hasDefinition(self::SERVICE_ID));
    }

    private function assertLeftAlone(ContainerBuilder $container, string $class = ConsumeMessagesCommand::class): void
    {
        new ConcurrentMessengerConsumerPass()->process($container);

        self::assertSame($class, $container->getDefinition(self::SERVICE_ID)->getClass());
        self::assertFalse($container->hasDefinition(ConcurrentWorkerFactory::class));
    }

    private function containerWithSymfonysCommand(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_ENABLED, true);
        $container->register(self::SERVICE_ID, ConsumeMessagesCommand::class)
            ->setArguments([
                new Reference('bus'),
                new Reference('receivers'),
                new Reference('dispatcher'),
                new Reference('logger'),
                ['queue'],
                new Reference('reset_listener'),
                ['bus'],
                new Reference('rate_limiters'),
                null,
                'bin/console',
                new Reference('cooldowns'),
            ])
            ->addTag('console.command');

        return $container;
    }
}
