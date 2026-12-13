<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\DebugHandlersListenerPass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\EventListener\ConsoleOnlyDebugHandlersListener;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\EventListener\DebugHandlersListener;
use Symfony\Component\HttpKernel\KernelEvents;

#[CoversClass(DebugHandlersListenerPass::class)]
#[CoversClass(ConsoleOnlyDebugHandlersListener::class)]
final class DebugHandlersListenerPassTest extends TestCase
{
    public function testWithCoroutinesTheListenerListensToConsoleCommandsOnly(): void
    {
        $container = $this->containerWithSymfonyListener(coroutinesEnabled: true);

        new DebugHandlersListenerPass()->process($container);

        $listener = $container->getDefinition(DebugHandlersListenerPass::SERVICE_ID);
        self::assertSame(ConsoleOnlyDebugHandlersListener::class, $listener->getClass());
        self::assertTrue($listener->hasTag('kernel.event_subscriber'));

        $inner = $listener->getArgument(0);
        self::assertInstanceOf(Reference::class, $inner);
        $innerDefinition = $container->getDefinition((string) $inner);
        self::assertSame(DebugHandlersListener::class, $innerDefinition->getClass());
        self::assertSame([null, true], $innerDefinition->getArguments());
        // the wrapped listener must not subscribe to kernel.request on its own
        self::assertSame([], $innerDefinition->getTags());

        $events = ConsoleOnlyDebugHandlersListener::getSubscribedEvents();
        self::assertArrayNotHasKey(KernelEvents::REQUEST, $events);
        self::assertArrayHasKey(ConsoleEvents::COMMAND, $events);
    }

    /**
     * Symfony 8.2 tags the listener kernel.reset, to put back the handler it installed for a request. The wrapper
     * installs one for the command and keeps it, so it is neither pooled nor reset for it - it has no reset().
     */
    public function testWithCoroutinesTheListenerIsNotResetBetweenRequests(): void
    {
        $container = $this->containerWithSymfonyListener(coroutinesEnabled: true);
        $container->getDefinition(DebugHandlersListenerPass::SERVICE_ID)->addTag('kernel.reset', ['method' => 'reset']);

        new DebugHandlersListenerPass()->process($container);

        $listener = $container->getDefinition(DebugHandlersListenerPass::SERVICE_ID);
        self::assertSame(ConsoleOnlyDebugHandlersListener::class, $listener->getClass());
        self::assertTrue($listener->hasTag('kernel.event_subscriber'));
        self::assertFalse($listener->hasTag('kernel.reset'));

        $inner = $listener->getArgument(0);
        self::assertInstanceOf(Reference::class, $inner);
        self::assertSame([], $container->getDefinition((string) $inner)->getTags());
    }

    /**
     * Without coroutines the bundle may share the kernel with a front controller that is not a Swoole server, where
     * the kernel.request subscription still matters.
     */
    public function testWithoutCoroutinesTheListenerIsLeftAlone(): void
    {
        $container = $this->containerWithSymfonyListener(coroutinesEnabled: false);

        new DebugHandlersListenerPass()->process($container);

        self::assertSame(
            DebugHandlersListener::class,
            $container->getDefinition(DebugHandlersListenerPass::SERVICE_ID)->getClass(),
        );
    }

    public function testAListenerTheApplicationReplacedIsLeftAlone(): void
    {
        $container = $this->containerWithSymfonyListener(coroutinesEnabled: true);
        $container->getDefinition(DebugHandlersListenerPass::SERVICE_ID)->setClass(self::class);

        new DebugHandlersListenerPass()->process($container);

        self::assertSame(self::class, $container->getDefinition(DebugHandlersListenerPass::SERVICE_ID)->getClass());
    }

    private function containerWithSymfonyListener(bool $coroutinesEnabled): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_ENABLED, $coroutinesEnabled);
        $container->register(DebugHandlersListenerPass::SERVICE_ID, DebugHandlersListener::class)
            ->setArguments([null, true])
            ->addTag('kernel.event_subscriber');

        return $container;
    }
}
