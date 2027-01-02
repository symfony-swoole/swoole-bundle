<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Monolog;

use Monolog\Handler\RotatingFileHandler as OriginalRotatingFileHandler;
use Monolog\Handler\StreamHandler as OriginalStreamHandler;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\ServiceProxifier;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use SwooleBundle\SwooleBundle\Component\Concurrency\ConsumerRetention;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class MonologProcessor implements CompileProcessor
{
    /**
     * Handlers writing to a shared stream, mapped to their coroutine safe replacement. Matched by exact
     * class name, a handler extending one of them keeps its own write() and would not be made safe by the
     * replacement anyway.
     */
    private const array COROUTINE_SAFE_HANDLERS = [
        OriginalStreamHandler::class => StreamHandler::class,
        OriginalRotatingFileHandler::class => RotatingFileHandler::class,
    ];

    public function process(ContainerBuilder $container, ServiceProxifier $proxifier): void
    {
        $loggerAliases = array_filter(
            $container->getAliases(),
            static fn(Alias $alias): bool => str_starts_with((string) $alias, 'monolog.logger')
        );
        $loggerSvcIds = array_map(static fn(Alias $alias): string => (string) $alias, $loggerAliases);
        $loggerSvcIds = array_unique($loggerSvcIds);

        foreach ($loggerSvcIds as $loggerSvcId) {
            $proxifier->proxifyService($loggerSvcId);
        }

        $this->overrideStreamHandlers($container);
    }

    private function overrideStreamHandlers(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $handlerId => $handlerDef) {
            $handlerClass = $handlerDef->getClass();

            if ($handlerClass === null || !isset(self::COROUTINE_SAFE_HANDLERS[$handlerClass])) {
                continue;
            }

            $handlerDef->setClass(self::COROUTINE_SAFE_HANDLERS[$handlerClass]);
            $handlerDef->addMethodCall('setSwoole', [new Reference(Swoole::class)]);
            $handlerDef->addMethodCall('setConsumerRetention', [new Reference(ConsumerRetention::class)]);
            $this->shareBetweenCoroutines($container, $handlerId, $handlerDef);
        }
    }

    /**
     * MonologBundle tags its handlers `kernel.reset`, and for that alone each coroutine would get a handler of its own
     * from a pool. The replacements are made to be shared: {@see CoroutineSafeWrites}. A pool of them costs a write
     * queue, a consumer coroutine and an open stream for each handler, which the worker keeps, and leaves several
     * consumers writing to one file, where nothing keeps the lines in order.
     *
     * Still reset for each request, as its processors may rely on that. The reset leaves the stream alone.
     *
     * A handler the application asks to have pooled is pooled.
     */
    private function shareBetweenCoroutines(
        ContainerBuilder $container,
        string $handlerId,
        Definition $handlerDef,
    ): void {
        $configuredStatefulServices = $container->hasParameter(ContainerConstants::PARAM_COROUTINES_STATEFUL_SERVICES)
            ? (array) $container->getParameter(ContainerConstants::PARAM_COROUTINES_STATEFUL_SERVICES)
            : [];

        if (
            $handlerDef->hasTag(ContainerConstants::TAG_STATEFUL_SERVICE)
            || $handlerDef->hasTag(ContainerConstants::TAG_SAFE_STATEFUL_SERVICE)
            || in_array($handlerId, $configuredStatefulServices, true)
        ) {
            return;
        }

        $handlerDef->addTag(ContainerConstants::TAG_SAFE_STATEFUL_SERVICE, ['reset_on_each_request' => true]);
    }
}
