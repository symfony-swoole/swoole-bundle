<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass;

use Assert\Assertion;
use Closure;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\DoctrineProcessor;
use SwooleBundle\SwooleBundle\Bridge\Monolog\MonologProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\{
    ClassModificationProcessor,
    CompileProcessor,
    Proxifier,
    ResetMethods,
    Tags,
    UnmanagedFactoryProxifier,
};
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Cache\CacheAdapterProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\BlockingContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Disposer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\PooledServicesResetter;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\StabilityChecker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher\EventDispatcherProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Form\FormProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpClient\HttpClientProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Mailer\MailerProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Mercure\MercureProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger\MessengerProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Security\SecurityProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\TaskWorker\TaskWorkerProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Twig\TwigProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebProfiler\WebProfilerProcessor;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\ResetInterface;
use UnexpectedValueException;

final class StatefulServicesPass implements CompilerPassInterface
{
    private const string POOLED_SERVICES_RESETTER = 'swoole_bundle.pooled_services_resetter';

    /**
     * Symfony 8.2's ResettableServicePass puts it on a non-shared service tagged kernel.reset: the dumped container
     * then hands each of its instances to Container::trackForReset().
     */
    private const string TAG_TRACKED_FOR_RESET = 'container.tracked_for_reset';

    private const array IGNORED_SERVICES = [
        BlockingContainer::class => true,
    ];

    private const array MANDATORY_SERVICES_TO_PROXIFY = [
        'kernel_proxy',
        'http_kernel',
        'annotations.reader',
        'logger',
        'profiler_listener',
        'debug.stopwatch',
        'request_stack',
        'router.request_context',
        'router',
        'router.default',
        'swoole_bundle.error_handler.symfony_error_handler',
    ];

    /**
     * Services which are proxified only when their definition allows it. Applications are free to redefine them
     * in a way which cannot be proxified at all, in such a case the proxification is silently skipped.
     */
    private const array OPTIONAL_SERVICES_TO_PROXIFY = [
        'slugger',
        // The translator carries the current request's locale: LocaleAwareListener writes it on every
        // kernel.request, so one shared instance has every concurrent request overwriting the locale of
        // all the others - a silent wrong-language bug. Both ids are listed for the same reason
        // `router` and `router.default`
        // are: `translator` is an alias, and in debug it resolves to the data collector decorating the
        // real one. Optional rather than mandatory because translation can be turned off entirely and
        // applications routinely decorate or replace the translator.
        'translator',
        'translator.default',
        // Same defect, same listener, one service along: LocaleSwitcher is tagged kernel.locale_aware
        // as well and keeps the locale in a property of its own, so leaving it shared would just move
        // the exception rather than fix it.
        'translation.locale_switcher',
        // Holds the firewall the current request matched, in $currentFirewallName and
        // $currentFirewallContext. SecurityBundle's FirewallListener writes them on kernel.request and
        // nulls them again on kernel.finish_request, so concurrent requests through different firewalls
        // hand each other the wrong logout URL - and each other's null, once one of them finishes.
        'security.logout_url_generator',
        // The security token is per-request state in both layers. `security.untracked_token_storage` is
        // the plain TokenStorage holding $token and the $initializer that LazyFirewallContext installs
        // on every authenticate(), and `security.token_storage` is the UsageTrackingTokenStorage wrapping
        // it, whose $enableUsageTracking the context listener toggles per request through a callback
        // wired in by RegisterTokenUsageTrackingPass. Sharing either across coroutines means sharing who
        // is logged in, so both are pooled - they already carry the kernel.reset tags the pool needs to
        // hand a clean instance to the next request.
        'security.untracked_token_storage',
        'security.token_storage',
        // The same defect SecurityProcessor fixes in AccessDecisionManager, one layer up in the class
        // that calls into it - and the one that actually shows, because templates ask it directly by
        // way of `is_granted()`. isGranted() pushes the decision being made onto $accessDecisionStack
        // and pops it in a finally, isGrantedForUser() does the same with $tokenStack, so a voter doing
        // any I/O suspends its coroutine mid-decision and leaves the stack non-empty for whoever runs
        // next: end() hands that request somebody else's decision, and the pops unwind in an order
        // nobody intended. Both stacks balance themselves, so no resetter is needed - one instance per
        // coroutine is the whole fix.
        'security.authorization_checker',
        // Holds when the consumer it belongs to started, in $workerStartedAt, and compares it against
        // the timestamp `messenger:stop-workers` writes to decide whether to stop. That is per-consumer
        // state on a service the container shares, which costs nothing while a process runs one
        // consumer - and is wrong the moment it runs two, as a task worker command group does: the
        // second WorkerStartedEvent overwrites the first consumer's start time, so a restart request
        // between the two starts is answered by neither.
        //
        // No resetter is needed: every run stamps it on WorkerStartedEvent before anything reads it.
        'messenger.listener.stop_worker_on_restart_signal_listener',
        // The same shape one listener along: $collect is raised when a message is received and lowered
        // when the worker next goes idle, so that the gc runs once per message rather than once per
        // poll. Two consumers in one process share the latch, and the one that goes idle first clears
        // it for the one still working, so the collection runs against a message that is not finished
        // and skips one that is.
        //
        // Pooling gives each consumer its own latch. What it cannot give them is their own peak memory
        // reading - memory_reset_peak_usage() is process-wide - so the per-message peak stays a figure
        // for the whole process whenever a group runs more than one consumer.
        'messenger.listener.reset_memory_usage',
        // The middleware that holds back messages dispatched from inside a handler until the handler
        // that dispatched them has returned. It does that with two properties of its own -
        // $isRootDispatchCallRunning, saying whether a dispatch is already in progress, and $queue,
        // holding what has been held back - on one instance shared by every bus in the process.
        //
        // One dispatch at a time is the assumption, and it holds for a console command or a single
        // consumer. It does not hold for two consumers in one task worker, nor in fact for two http
        // requests dispatching at once, which is the same defect this bundle exists to fix elsewhere.
        //
        // What it costs is quiet and hard to trace back: the second dispatch to arrive sees a root
        // call already running and queues its message behind the first one's, so a message meant to
        // go out when handler A returned goes out when handler B did - or, if the flush has already
        // run, not at all.
        //
        // Both properties are cleared in a finally at the end of a root dispatch, so a coroutine's
        // instance comes back to the pool empty and no resetter is needed.
        'messenger.middleware.dispatch_after_current_bus',
        // New in Symfony 8.2, and the same shape: the flow context middleware keeps the envelopes being
        // handled on itself, in $handling - pushed before the rest of the bus runs and popped in a finally
        // after - and a message dispatched while one is handled takes its propagated stamps from end() of
        // that stack, and its CausationStamp too when identity stamps are on. Shared, the stack holds
        // every coroutine's handling at once: a request dispatching while a consumer handles a message is
        // stamped as caused by it, and carries its stamps on.
        //
        // The stack balances itself, so a coroutine's instance comes back to the pool empty and no
        // resetter is needed.
        'messenger.middleware.flow_context',
        // Also new in Symfony 8.2: the listener that runs controller attributes' listeners keeps the
        // failures they recovered from, between kernel.controller and kernel.controller_arguments, in a
        // WeakMap keyed by the request - made once, in its constructor. Each request touches only its own
        // entry, but the map is one object every coroutine writes, and a concurrency checker that tracks
        // objects rather than keys reports every request after the first.
        //
        // An instance per coroutine gives each its own map. No resetter is needed: an entry is unset as
        // its request reaches kernel.controller_arguments, and goes with the request if it never does.
        'kernel.controller_attributes_listener',
        // From Symfony 8.2 on, the HTML error renderer works out the page's CSP nonces as it starts rendering and keeps
        // them in $nonces, for the dumper it makes further down the same render - after includes and dumps that may
        // yield to another coroutine rendering its own error page. Shared, one request's error page can carry the
        // other's nonces, and the browser refuses its scripts and styles.
        //
        // No resetter is needed: every render writes $nonces before it reads them.
        'error_handler.error_renderer.html',
        // Messenger's own reset listener, which holds per-consumer state from Symfony 8.1 on: every
        // messenger:consume calls setInterval() at start-up, and a counter of its own decides which
        // message the reset falls on. Two consumers in one task worker share both, so the second one's
        // setInterval() is a write to the instance the first is already counting on - the interval and
        // the count it then resets by are somebody else's.
        //
        // An instance per coroutine gives each consumer the two it asked for. No resetter is needed: the
        // interval is written on every worker start, before anything reads it.
        'messenger.listener.reset_services',
        // The same shape, and new in Symfony 8.1 as well: DoctrineBundle registers messenger's PostgreSQL
        // LISTEN/NOTIFY listener once per Doctrine transport, and each worker start writes onto it the
        // connection it listens on, the deadline it waits until and the queues it waits for. Shared
        // between two consumers, those belong to whichever started last, and the one that did not is
        // left waiting on a connection it never asked for - or, on anything but PostgreSQL, on the
        // nothing the listener found.
        //
        // On PostgreSQL pooling has one consequence worth knowing: the connections the listener waits on
        // are not configured, they are handed to it by DoctrineTransportFactory as it builds each
        // transport, so a coroutine's instance knows the connections built in that coroutine. A consumer
        // that finds none waits out its idle timeout instead of a NOTIFY, which is what messenger did
        // before 8.1 and what every consumer of a non-PostgreSQL transport does anyway.
        'messenger.transport.doctrine.pg_notify_on_idle_listener',
        // The listener that hands the request's locale to every locale-aware service keeps two arrays
        // while it does it: $storedLocales, the locales to put back when a request ends, keyed by the
        // request, and $initializedServices, the ones it has already set. Both are per request on a
        // service the container shares, so two requests at once write each other's - which is the defect
        // the translator two entries up is pooled for, one listener along. No resetter is needed: the
        // stored locales are unset as each request finishes, and the initialized set is a memo that
        // costs one setLocale() to rebuild.
        'locale_aware_listener',
        // The form registry, for the one property of it that is not a cache. $checkedTypes is the set of
        // types it is resolving right now, raised on the way into resolveType() and unset on the way out,
        // and what it is there for is to see a type that asks for itself. Two coroutines building forms
        // at once are two resolutions writing that set, and were the write not stopped, one of them could
        // be told its types are circular because the other is in the middle of its own.
        'form.registry',
        // The firewall keeps the exception listener of each request in an SplObjectStorage, registered on
        // kernel.request and unregistered on finish_request, which is a write per request on a listener
        // the container shares. Both ids are listed for the reason `router` and `router.default` are:
        // with the profiler on, `security.firewall` is an alias to the traceable subclass, which holds
        // the wrapped listeners of the request on top of that and carries `kernel.reset` - so that one
        // is already pooled by its tag, and the plain listener, which carries no tag at all, is not.
        'security.firewall',
        'debug.security.firewall',
    ];

    private const array SERVICE_RESETTING_PRIORITIES = [
        'profiler' => 1000,
    ];

    private const array COMPILE_PROCESSORS = [
        EventDispatcherProcessor::class => [
            'class' => EventDispatcherProcessor::class,
            'priority' => 0,
        ],
        CacheAdapterProcessor::class => [
            'class' => CacheAdapterProcessor::class,
            'priority' => 0,
        ],
        DoctrineProcessor::class => [
            'class' => DoctrineProcessor::class,
            'priority' => 0,
        ],
        MonologProcessor::class => [
            'class' => MonologProcessor::class,
            'priority' => 0,
        ],
        TwigProcessor::class => [
            'class' => TwigProcessor::class,
            'priority' => 0,
        ],
        FormProcessor::class => [
            'class' => FormProcessor::class,
            'priority' => 0,
        ],
        SecurityProcessor::class => [
            'class' => SecurityProcessor::class,
            'priority' => 0,
        ],
        MessengerProcessor::class => [
            'class' => MessengerProcessor::class,
            'priority' => 0,
        ],
        MailerProcessor::class => [
            'class' => MailerProcessor::class,
            'priority' => 0,
        ],
        TaskWorkerProcessor::class => [
            'class' => TaskWorkerProcessor::class,
            'priority' => 0,
        ],
        WebProfilerProcessor::class => [
            'class' => WebProfilerProcessor::class,
            'priority' => 0,
        ],
        HttpClientProcessor::class => [
            'class' => HttpClientProcessor::class,
            'priority' => 0,
        ],
        MercureProcessor::class => [
            'class' => MercureProcessor::class,
            'priority' => 0,
        ],
    ];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(ContainerConstants::PARAM_COROUTINES_ENABLED)) {
            return;
        }

        if (!$container->getParameter(ContainerConstants::PARAM_COROUTINES_ENABLED)) {
            return;
        }

        $this->detectKernelClass($container);
        $modificationProcessor = new ClassModificationProcessor($container);
        $proxifier = $this->createDefaultProxifier($container, $modificationProcessor);
        $this->runCompileProcessors($container, $proxifier);
        $resetters = $this->getServiceResetters($container);
        $this->proxifyKnownStatefulServices($container, $proxifier, $resetters);
        $this->proxifyUnmanagedFactories($container, $modificationProcessor, $resetters);
        $this->makeLazyHandlesOfPooledServicesEager($container);
        $this->reduceServiceResetters($container, $proxifier);
        $this->configureServicePoolContainer($container, $proxifier);
        $this->resetPooledServicesWhereAssigned($container, $proxifier);
        $this->untrackNonSharedServicesForReset($container);
    }

    /**
     * Symfony 8.2 tracks every instance of a non-shared service tagged kernel.reset - in a WeakMap on the container,
     * written by trackForReset() as the instance is made (the container.tracked_for_reset tag) - and services_resetter
     * resets all of them whenever it runs. With coroutines that is at the start of every request, and the instances
     * are every coroutine's: one request starting resets the non-shared instances another is in the middle of using.
     *
     * Not tracked, a non-shared instance is what it was before 8.2: its own caller's, made fresh for it and reset by
     * nobody else. trackForReset() is final, so it is the tag and the resetter's map that go.
     */
    private function untrackNonSharedServicesForReset(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds(self::TAG_TRACKED_FOR_RESET)) as $serviceId) {
            $container->getDefinition($serviceId)->clearTag(self::TAG_TRACKED_FOR_RESET);
        }

        if (!$container->hasDefinition('services_resetter')) {
            return;
        }

        $resetter = $container->getDefinition('services_resetter');

        if (!array_key_exists(2, $resetter->getArguments())) {
            return;
        }

        $resetter->replaceArgument(2, null);
    }

    private function runCompileProcessors(ContainerBuilder $container, Proxifier $proxifier): void
    {
        $compileProcessors = $container->getParameter(ContainerConstants::PARAM_COROUTINES_COMPILE_PROCESSORS);

        if (!is_array($compileProcessors)) {
            throw new UnexpectedValueException('Invalid compiler processors provided');
        }

        /** @var array<string, mixed>|null $doctrineConfig */
        $doctrineConfig = $container->hasParameter(
            ContainerConstants::PARAM_COROUTINES_DOCTRINE_COMPILE_PROCESSOR_CONFIG
        )
            ? $container->getParameter(ContainerConstants::PARAM_COROUTINES_DOCTRINE_COMPILE_PROCESSOR_CONFIG)
            : null;

        $defaultProcessors = self::COMPILE_PROCESSORS;

        if ($doctrineConfig !== null) {
            $defaultProcessors[DoctrineProcessor::class]['config'] = $doctrineConfig;
        }

        /** @var array<array{class: class-string<CompileProcessor>, priority: int}> $compileProcessors */
        $compileProcessors = array_merge(array_values($defaultProcessors), $compileProcessors);

        /**
         * @var Closure(
         *  array<int, array<array{class: class-string<CompileProcessor>, config?: array<string, mixed>}>>,
         *  array{class: class-string<CompileProcessor>, priority?: int, config?: array<string, mixed>}
         *  ): array<int, array<array{class: class-string<CompileProcessor>, config?: array<string, mixed>}>> $reducer
         * @phpstan-ignore varTag.nativeType
         */
        $reducer = static function (array $processors, array $processorConfig): array {
            $priority = $processorConfig['priority'] ?? 0;
            $processors[$priority][] = $processorConfig;

            return $processors;
        };

        $compileProcessors = array_reduce(
            $compileProcessors,
            $reducer,
            []
        );
        // highest priority first, as Symfony runs compiler passes; the order of the list within one priority
        krsort($compileProcessors);
        /**
         * @var array<int, array{
         *     class: class-string<CompileProcessor>,
         *     priority?: int,
         *     config?: array<string, mixed>,
         * }> $compileProcessors
         */
        $compileProcessors = array_merge(...array_values($compileProcessors));

        foreach ($compileProcessors as $processorConfig) {
            /** @var CompileProcessor $processor */
            $processor = isset($processorConfig['config'])
                ? new $processorConfig['class']($processorConfig['config'])
                : new $processorConfig['class']();
            $processor->process($container, $proxifier);
        }
    }

    /**
     * @param array<string, string> $resetters
     */
    private function proxifyKnownStatefulServices(
        ContainerBuilder $container,
        Proxifier $proxifier,
        array $resetters,
    ): void {
        /** @var array<string, array<array<string, mixed>>> $resettableStatefulServices */
        $resettableStatefulServices = array_filter(
            $container->findTaggedServiceIds('kernel.reset'),
            ResetMethods::tagsResetBetweenRequests(...),
        );
        /** @var array<string, array<string, mixed>|null> $taggedStatefulServices */
        $taggedStatefulServices = $container->findTaggedServiceIds(ContainerConstants::TAG_STATEFUL_SERVICE);
        /** @var array<string> $configuredStatefulServices */
        $configuredStatefulServices = $container->getParameter(ContainerConstants::PARAM_COROUTINES_STATEFUL_SERVICES);
        $dataCollectorServices = $container->findTaggedServiceIds('data_collector');
        $servicesToProxify = array_merge(
            array_keys($resettableStatefulServices),
            array_keys($taggedStatefulServices),
            $configuredStatefulServices,
            array_keys($dataCollectorServices),
            self::MANDATORY_SERVICES_TO_PROXIFY,
            self::OPTIONAL_SERVICES_TO_PROXIFY,
        );
        $servicesToProxify = array_unique($servicesToProxify);
        $optionalServices = array_flip(self::OPTIONAL_SERVICES_TO_PROXIFY);

        foreach ($servicesToProxify as $serviceId) {
            if (isset(self::IGNORED_SERVICES[$serviceId])) {
                continue;
            }

            if (!$container->has($serviceId)) {
                continue;
            }

            if ($this->isTemplate($container, $serviceId)) {
                continue;
            }

            if (isset($optionalServices[$serviceId]) && !$this->isOptionalServiceProxifiable($container, $serviceId)) {
                continue;
            }

            $resetter = $resetters[$serviceId] ?? null;

            if ($resetter !== null && str_starts_with($resetter, '?')) {
                $definition = $container->findDefinition($serviceId);
                $definitionClass = $definition->getClass();

                if ($definitionClass !== null && interface_exists($definitionClass)) {
                    $resetter = null;
                } else {
                    Assertion::classExists($definitionClass);
                    $resetter = substr($resetter, 1);

                    if (!method_exists($definitionClass, $resetter)) {
                        $resetter = null;
                    }
                }
            }

            $resetter ??= $this->resolveResetInterfaceResetter($container, $serviceId);

            $resetPriority = self::SERVICE_RESETTING_PRIORITIES[$serviceId] ?? 0;
            $proxifier->proxifyService($serviceId, $resetter, $resetPriority);
        }
    }

    /**
     * The resetters above come from Symfony's `services_resetter`, which only ever lists services
     * tagged `kernel.reset`. That tag is added automatically to every `ResetInterface` implementation
     * which goes through autoconfiguration - but bundles registering their own services (FrameworkBundle's
     * data collectors, MonologBundle's loggers, DoctrineBundle's and SecurityBundle's debug/traceable
     * decorators, ...) do not autoconfigure them, so they carry no `kernel.reset` tag at all.
     *
     * Such a service still gets pooled here (it is a data collector, or it is reachable through one of
     * the other stateful-service sources above), but with a null resetter it is never reset, while its
     * instance keeps being recycled across coroutines - so whatever it accumulates during one request
     * is still there for every later request served by the same instance, forever.
     *
     * Implementing `ResetInterface` is Symfony's own declaration that `reset()` is the correct way to
     * return the service to its between-requests state, so it is safe to fall back to it whenever no
     * explicit resetter was configured.
     */
    private function resolveResetInterfaceResetter(ContainerBuilder $container, string $serviceId): ?string
    {
        $definitionClass = $container->findDefinition($serviceId)->getClass();

        if ($definitionClass === null || !class_exists($definitionClass)) {
            return null;
        }

        if (!is_a($definitionClass, ResetInterface::class, true)) {
            return null;
        }

        return 'reset';
    }

    /**
     * Symfony 8.2 hands the profiler listener a lazy handle on the profiler instead of the profiler itself:
     *
     * ```php
     * ->set('.lazy_profiler', Profiler::class)
     *     ->factory('current')
     *     ->args([[service('profiler')]])
     *     ->lazy()
     * ```
     *
     * The profiler is pooled, and what `service('profiler')` gives is the pool's proxy - a subclass of Profiler
     * holding the pool in a property of its own. A native lazy proxy takes over the object its factory returns,
     * and PHP refuses one that is not of the proxied class itself, or a subclass adding no property:
     * "The real instance class ... is not compatible with the proxy class". The first request that reaches
     * the profiler fails with it.
     *
     * Such a handle has nothing left to be lazy about - the pool's proxy defers everything to the instance of
     * the coroutine that calls it, and is cheap to build - so it is made eager.
     */
    private function makeLazyHandlesOfPooledServicesEager(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $definition) {
            if (!$definition->isLazy() || $definition->getFactory() !== 'current') {
                continue;
            }

            $handled = $definition->getArguments()[0][0] ?? null;

            if (!$handled instanceof Reference) {
                continue;
            }

            if (!$container->hasDefinition(sprintf('%s.swoole_coop.wrapped', $handled))) {
                continue;
            }

            $definition->setLazy(false);
        }
    }

    /**
     * Bundles that build one service per firewall - or per anything else configured more than once - register
     * a template for the copies to be made from, and leave whatever only a copy can know as an `abstract_arg()`.
     * SecurityBundle does it for its context listener, scheb/2fa-bundle for its provider preparation listener
     * and its authenticator. Some mark the template abstract, many do not, and the tags on it stay where they
     * are - a copy does not inherit them - so a `kernel.reset` on the template is enough to put its id among
     * the services to proxify.
     *
     * Such a definition can never be instantiated, so there is nothing to pool. Nothing uses it either, and
     * Symfony would remove it, but a pool built around it refers to it for real, and the container then fails
     * to dump:
     *
     *     Argument N of service "scheb_two_factor.security.provider_preparation_listener" is abstract:
     *     Firewall name.
     *
     * So the template is left exactly as the bundle registered it, and each copy is pooled or not by the tags
     * on its own definition.
     */
    private function isTemplate(ContainerBuilder $container, string $serviceId): bool
    {
        $definition = $container->findDefinition($serviceId);

        if ($definition->isAbstract()) {
            return true;
        }

        foreach ($definition->getArguments() as $argument) {
            if ($argument instanceof AbstractArgument) {
                return true;
            }
        }

        return false;
    }

    /**
     * A service cannot be proxified when there is no concrete class to generate the proxy from, which happens
     * when the service definition class is an interface or when it is not known at all.
     */
    private function isOptionalServiceProxifiable(ContainerBuilder $container, string $serviceId): bool
    {
        $definitionClass = $container->findDefinition($serviceId)->getClass();

        return $definitionClass !== null && !interface_exists($definitionClass);
    }

    /**
     * @param array<string, string> $resetters
     */
    private function proxifyUnmanagedFactories(
        ContainerBuilder $container,
        ClassModificationProcessor $modificationProcessor,
        array $resetters,
    ): void {
        $factoryProxifier = new UnmanagedFactoryProxifier($container, $modificationProcessor);
        /** @var array<string, array<string, mixed>|null> $factoriesToProxify */
        $factoriesToProxify = $container->findTaggedServiceIds(ContainerConstants::TAG_UNMANAGED_FACTORY);
        $factoriesToProxify = array_unique(array_keys($factoriesToProxify));

        foreach ($factoriesToProxify as $serviceId) {
            if (isset(self::IGNORED_SERVICES[$serviceId])) {
                continue;
            }

            if (!$container->has($serviceId)) {
                continue;
            }

            if ($this->isTemplate($container, $serviceId)) {
                continue;
            }

            $factoryProxifier->proxifyService($serviceId);
        }
    }

    private function createDefaultProxifier(
        ContainerBuilder $container,
        ClassModificationProcessor $modificationProcessor,
    ): Proxifier {
        return new Proxifier(
            $container,
            $modificationProcessor,
            $this->findPairedServices($container, ContainerConstants::TAG_STABILITY_CHECKER),
            $this->findPairedServices($container, ContainerConstants::TAG_DISPOSER),
        );
    }

    /**
     * The services of a tag, by the class each says it supports: what a pool of that class is paired with.
     *
     * @return array<class-string, string>
     */
    private function findPairedServices(ContainerBuilder $container, string $tag): array
    {
        $paired = [];

        foreach (array_keys($container->findTaggedServiceIds($tag)) as $svcId) {
            /** @var class-string<Disposer|StabilityChecker> $svcClass */
            $svcClass = $container->findDefinition($svcId)->getClass();
            $paired[$svcClass::getSupportedClass()] = $svcId;
        }

        return $paired;
    }

    /**
     * The method each service listed by `services_resetter` is reset with between requests, "?"-prefixed
     * when the service may not have it. A service whose methods all run only on shutdown is left out.
     *
     * @return array<string, string>
     */
    private function getServiceResetters(ContainerBuilder $container): array
    {
        $resetterDef = $container->findDefinition('services_resetter');
        $resetMethods = $resetterDef->getArgument(1);
        Assertion::isArray($resetMethods);
        $resetters = [];

        foreach ($resetMethods as $serviceId => $methods) {
            $resetter = ResetMethods::betweenRequests((string) $serviceId, $methods);

            if ($resetter === null) {
                continue;
            }

            $resetters[(string) $serviceId] = $resetter;
        }

        return $resetters;
    }

    /**
     * Leaves in services_resetter what can be reset while other coroutines run: the services pooled with a resetter,
     * which resetPooledServicesWhereAssigned() has reset in the calling coroutine only, and the shared ones whose tag
     * asks for it (reset_on_each_request). Any other shared service is in use by other coroutines, so it goes.
     *
     * The pooled ones stay whatever their tag says. At the start of a request the coroutine holds none of them, so
     * it costs nothing there. A loop that stays in one coroutine - a messenger consumer, or a worker of the
     * application's own that calls services_resetter between its iterations - gives nothing back to a pool until it
     * ends, so services_resetter is all that resets what it holds. Without them, a stopwatch or a debug log processor
     * keeps every event of every iteration for as long as the process lives.
     */
    private function reduceServiceResetters(ContainerBuilder $container, Proxifier $proxifier): void
    {
        $resetterDef = $container->findDefinition('services_resetter');
        /** @var IteratorArgument $resetters */
        $resetters = $resetterDef->getArgument(0);
        $resetMethods = $resetterDef->getArgument(1);
        Assertion::isArray($resetMethods);
        $newResetters = [];
        $newResetMethods = [];

        foreach ($resetters->getValues() as $serviceId => $value) {
            $valueDef = $container->findDefinition((string) $value);
            /** @var class-string $classString */
            $classString = $valueDef->getClass();
            $tags = new Tags($classString, $valueDef->getTags());

            if (!$tags->resetOnEachRequest() && $proxifier->getPoolWithResetter((string) $value) === null) {
                continue;
            }

            $newResetters[$serviceId] = $value;
            $newResetMethods[$serviceId] = $resetMethods[$serviceId];
        }

        $resetters->setValues($newResetters);
        $resetterDef->setArgument(1, $newResetMethods);
    }

    /**
     * Takes the services whose pool has a resetter out of services_resetter and hands them to
     * PooledServicesResetter, which services_resetter resets in their place. Their pool resets every instance a
     * coroutine gives back, so a free instance never needs it, and the one a coroutine holds is reached in the
     * pool without going through the proxy. services_resetter stays Symfony's own, so whatever type-hints it on
     * any Symfony version still gets it.
     */
    private function resetPooledServicesWhereAssigned(ContainerBuilder $container, Proxifier $proxifier): void
    {
        $resetterDef = $container->findDefinition('services_resetter');
        $resetters = $resetterDef->getArgument(0);
        $resetMethods = $resetterDef->getArgument(1);

        if (
            !(
                $resetters instanceof IteratorArgument
                || $resetters instanceof ServiceLocatorArgument
            )
            || !is_array($resetMethods)
        ) {
            return;
        }

        $kept = [];
        $keptMethods = [];
        $pooled = [];

        foreach ($resetters->getValues() as $serviceId => $value) {
            $poolId = $proxifier->getPoolWithResetter((string) $value);

            if ($poolId === null || !isset($resetMethods[$serviceId])) {
                $kept[$serviceId] = $value;
                $keptMethods[$serviceId] = $resetMethods[$serviceId] ?? null;

                continue;
            }

            // PooledServicesResetter runs the methods by name - Symfony 8.2 lists them as triples, and marks those
            // it runs only when the kernel shuts down, which a pooled instance must not get after every request
            $methods = ResetMethods::allBetweenRequests((string) $serviceId, $resetMethods[$serviceId]);

            if ($methods === []) {
                continue;
            }

            $pooled[] = [new Reference($poolId), $methods];
        }

        if ($pooled === []) {
            return;
        }

        $container->setDefinition(
            self::POOLED_SERVICES_RESETTER,
            new Definition(PooledServicesResetter::class, [$pooled, new Reference(Swoole::class)]),
        );
        $kept[self::POOLED_SERVICES_RESETTER] = new Reference(self::POOLED_SERVICES_RESETTER);
        $keptMethods[self::POOLED_SERVICES_RESETTER] = ['reset'];
        $resetters->setValues($kept);
        $resetterDef->setArgument(1, array_filter($keptMethods, static fn(mixed $methods): bool => $methods !== null));
    }

    private function configureServicePoolContainer(ContainerBuilder $container, Proxifier $proxifier): void
    {
        $poolEntryDefs = $proxifier->getProxifiedServicePoolEntryDefs();
        $poolContainerDef = $container->findDefinition(ServicePoolContainer::class);
        $poolContainerDef->setArgument(0, $poolEntryDefs);
    }

    private function detectKernelClass(ContainerBuilder $container): void
    {
        $kernelClass = $this->resolveKernelClass($container);
        if ($kernelClass === null) {
            throw new UnexpectedValueException('Cannot detect kernel class.');
        }

        $kernelProxy = $container->findDefinition('kernel_proxy');
        $kernelProxy->setClass($kernelClass);
    }

    private function resolveKernelClass(ContainerBuilder $container): ?string
    {
        if ($container->hasDefinition('kernel')) {
            $kernelClass = $container->getDefinition('kernel')->getClass();

            if ($kernelClass !== null && $kernelClass !== '') {
                return $kernelClass;
            }
        }

        foreach ($container->getResources() as $resource) {
            if (!$resource instanceof FileResource) {
                continue;
            }

            $content = file_get_contents($resource->getResource());
            Assertion::string($content);

            if (!preg_match('/namespace\s+([A-Za-z0-9_\\\\]+);/', $content, $namespaceMatches)) {
                continue;
            }

            if (preg_match('/class\s+([A-Za-z0-9_]+)\s+extends\s+[A-Za-z0-9_]*Kernel\b/', $content, $classMatches)) {
                return $namespaceMatches[1] . '\\' . $classMatches[1];
            }
        }

        return null;
    }
}
