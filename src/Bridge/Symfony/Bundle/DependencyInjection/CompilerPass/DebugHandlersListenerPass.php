<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\EventListener\ConsoleOnlyDebugHandlersListener;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\EventListener\DebugHandlersListener;

/**
 * With coroutines, Symfony's DebugHandlersListener listens to console.command only, see
 * ConsoleOnlyDebugHandlersListener. Has to run before RegisterListenersPass reads the subscribed events off the
 * definition's class.
 *
 * The listener's tags go to the wrapper, but for `kernel.reset`, which Symfony 8.2 adds so that a reset puts back the
 * exception handler the listener installed for a request. The wrapper installs one handler, for the command, and keeps
 * it for as long as the command runs: tagged, it was pooled as per-request state again, and every reset of the pool -
 * after each request or message - failed on a reset() it does not have.
 */
final class DebugHandlersListenerPass implements CompilerPassInterface
{
    public const string SERVICE_ID = 'debug.debug_handlers_listener';

    private const string INNER_SERVICE_ID = 'swoole_bundle.debug_handlers_listener.inner';

    public function process(ContainerBuilder $container): void
    {
        if (
            !$container->hasParameter(ContainerConstants::PARAM_COROUTINES_ENABLED)
            || !$container->getParameter(ContainerConstants::PARAM_COROUTINES_ENABLED)
            || !$container->hasDefinition(self::SERVICE_ID)
        ) {
            return;
        }

        $listener = $container->getDefinition(self::SERVICE_ID);

        if ($listener->getClass() !== DebugHandlersListener::class) {
            return;
        }

        $inner = clone $listener;
        $inner->clearTags()->setPublic(false);
        $container->setDefinition(self::INNER_SERVICE_ID, $inner);

        $consoleOnly = new Definition(ConsoleOnlyDebugHandlersListener::class, [new Reference(self::INNER_SERVICE_ID)]);
        $tags = $listener->getTags();
        unset($tags['kernel.reset']);
        $consoleOnly->setTags($tags)->setPublic($listener->isPublic());
        $container->setDefinition(self::SERVICE_ID, $consoleOnly);
    }
}
