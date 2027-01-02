<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Monolog;

use Monolog\Handler\RotatingFileHandler as OriginalRotatingFileHandler;
use Monolog\Handler\StreamHandler as OriginalStreamHandler;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Monolog\MonologProcessor;
use SwooleBundle\SwooleBundle\Bridge\Monolog\RotatingFileHandler;
use SwooleBundle\SwooleBundle\Bridge\Monolog\StreamHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\{
    ClassModificationProcessor,
    Proxifier,
};
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Component\Concurrency\ConsumerRetention;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class MonologProcessorTest extends TestCase
{
    public function testStreamBasedHandlersAreReplacedByTheirCoroutineSafeCounterpart(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('monolog.handler.main', new Definition(OriginalStreamHandler::class));
        $container->setDefinition('monolog.handler.rotating', new Definition(OriginalRotatingFileHandler::class));

        new MonologProcessor()->process($container, self::newProxifier($container));

        self::assertSame(
            StreamHandler::class,
            $container->getDefinition('monolog.handler.main')->getClass(),
        );
        self::assertSame(
            RotatingFileHandler::class,
            $container->getDefinition('monolog.handler.rotating')->getClass(),
        );
    }

    /**
     * The retention is what lets a handler's write queue keep its file open while a worker runs, and close it
     * once the worker begins to exit.
     */
    public function testReplacedHandlersGetTheSwooleAdapterAndTheConsumerRetentionInjected(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('monolog.handler.main', new Definition(OriginalStreamHandler::class));

        new MonologProcessor()->process($container, self::newProxifier($container));

        $methodCalls = $container->getDefinition('monolog.handler.main')->getMethodCalls();

        self::assertCount(2, $methodCalls);
        self::assertSame('setSwoole', $methodCalls[0][0]);
        self::assertEquals([new Reference(Swoole::class)], $methodCalls[0][1]);
        self::assertSame('setConsumerRetention', $methodCalls[1][0]);
        self::assertEquals([new Reference(ConsumerRetention::class)], $methodCalls[1][1]);
    }

    /**
     * MonologBundle tags its handlers kernel.reset, which is what would have them pooled. A pool of handlers is a
     * write queue, a consumer coroutine and an open stream for each, and nothing keeping their lines in order.
     */
    public function testReplacedHandlersAreSharedByCoroutinesAndResetOnEachRequest(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(
            'monolog.handler.main',
            new Definition(OriginalStreamHandler::class)->addTag('kernel.reset', ['method' => 'reset']),
        );
        $proxifier = self::newProxifier($container);

        new MonologProcessor()->process($container, $proxifier);
        $proxifier->proxifyService('monolog.handler.main', 'reset');

        $definition = $container->getDefinition('monolog.handler.main');

        self::assertSame(StreamHandler::class, $definition->getClass());
        self::assertSame(
            [['reset_on_each_request' => true]],
            $definition->getTag(ContainerConstants::TAG_SAFE_STATEFUL_SERVICE),
        );
        self::assertSame([], $proxifier->getProxifiedServicePoolEntryDefs());
    }

    public function testAHandlerTheApplicationTagsStatefulIsPooled(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(
            'monolog.handler.main',
            new Definition(OriginalStreamHandler::class)->addTag(ContainerConstants::TAG_STATEFUL_SERVICE),
        );

        new MonologProcessor()->process($container, self::newProxifier($container));

        self::assertFalse(
            $container->getDefinition('monolog.handler.main')->hasTag(ContainerConstants::TAG_SAFE_STATEFUL_SERVICE),
        );
    }

    public function testAHandlerTheApplicationListsAsStatefulIsPooled(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('monolog.handler.main', new Definition(OriginalStreamHandler::class));
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_STATEFUL_SERVICES, ['monolog.handler.main']);

        new MonologProcessor()->process($container, self::newProxifier($container));

        self::assertFalse(
            $container->getDefinition('monolog.handler.main')->hasTag(ContainerConstants::TAG_SAFE_STATEFUL_SERVICE),
        );
    }

    public function testHandlersWritingToNoSharedStreamAreLeftAlone(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('monolog.handler.test', new Definition(TestHandler::class));

        new MonologProcessor()->process($container, self::newProxifier($container));

        $definition = $container->getDefinition('monolog.handler.test');

        self::assertSame(TestHandler::class, $definition->getClass());
        self::assertSame([], $definition->getMethodCalls());
        self::assertSame([], $definition->getTags());
    }

    /**
     * Without any monolog.logger alias in the container the proxifier is never asked to do anything.
     */
    private static function newProxifier(ContainerBuilder $container): Proxifier
    {
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());

        return new Proxifier($container, new ClassModificationProcessor($container));
    }
}
