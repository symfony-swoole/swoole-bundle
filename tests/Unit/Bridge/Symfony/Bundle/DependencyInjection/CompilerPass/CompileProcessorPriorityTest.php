<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServicesPass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestAppKernel;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * swoole.platform.coroutines.compile_processors[].priority: higher runs first, as with Symfony's compiler
 * passes, and the bundle's own processors have priority 0.
 */
#[CoversClass(StatefulServicesPass::class)]
final class CompileProcessorPriorityTest extends TestCase
{
    protected function setUp(): void
    {
        RecordingCompileProcessor::forget();
    }

    public function testProcessorsRunByPriorityHighestFirst(): void
    {
        $this->process([
            ['name' => 'low', 'priority' => -10],
            ['name' => 'zero', 'priority' => 0],
            ['name' => 'high', 'priority' => 100],
            ['name' => 'middle', 'priority' => 50],
        ]);

        self::assertSame(
            [
                'high (before the bundle)',
                'middle (before the bundle)',
                'zero (after the bundle)',
                'low (after the bundle)',
            ],
            RecordingCompileProcessor::runs(),
        );
    }

    public function testProcessorsOfOnePriorityRunInTheOrderOfTheList(): void
    {
        $this->process([
            ['name' => 'first', 'priority' => 10],
            ['name' => 'second', 'priority' => 10],
            ['name' => 'third', 'priority' => 10],
        ]);

        self::assertSame(
            ['first (before the bundle)', 'second (before the bundle)', 'third (before the bundle)'],
            RecordingCompileProcessor::runs(),
        );
    }

    /**
     * @param list<array{name: string, priority: int}> $processors
     */
    private function process(array $processors): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.bundles', []);
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_ENABLED, true);
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_MAX_SVC_INSTANCES, 20);
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_STATEFUL_SERVICES, []);
        $container->setParameter(
            ContainerConstants::PARAM_COROUTINES_COMPILE_PROCESSORS,
            array_map(
                static fn(array $processor): array => [
                    'class' => RecordingCompileProcessor::class,
                    'priority' => $processor['priority'],
                    'config' => ['name' => $processor['name']],
                ],
                $processors,
            ),
        );
        $container->register('kernel', TestAppKernel::class);
        $container->register('kernel_proxy');
        $container->register(ServicePoolContainer::class, ServicePoolContainer::class);
        $container->register('event_dispatcher', EventDispatcher::class);
        $container->register('services_resetter', 'Symfony\Component\DependencyInjection\ServicesResetter')
            ->setArguments([new IteratorArgument([]), []]);

        new StatefulServicesPass()->process($container);
    }
}
