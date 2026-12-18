<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\HttpClient;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\{
    ClassModificationProcessor,
    Proxifier,
};
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpClient\HttpClientProcessor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[CoversClass(HttpClientProcessor::class)]
final class HttpClientProcessorTest extends TestCase
{
    private const string DEBUG_CLIENT_ID = '.debug.http_client';

    public function testTheTracedClientIsPooled(): void
    {
        $container = $this->newContainer();
        $container->register(self::DEBUG_CLIENT_ID, TraceableHttpClient::class);

        $this->process($container);

        self::assertSame(
            [[]],
            $container->getDefinition(self::DEBUG_CLIENT_ID)->getTag(ContainerConstants::TAG_STATEFUL_SERVICE),
        );
    }

    /**
     * An application registering several http clients gets a traced client each, and every one of them
     * accumulates traces of its own.
     */
    public function testEveryTracedClientInTheContainerIsPooled(): void
    {
        $container = $this->newContainer();
        $container->register(self::DEBUG_CLIENT_ID, TraceableHttpClient::class);
        $container->register('.debug.saltedge.client', TraceableHttpClient::class);

        $this->process($container);

        foreach ([self::DEBUG_CLIENT_ID, '.debug.saltedge.client'] as $id) {
            self::assertSame(
                [[]],
                $container->getDefinition($id)->getTag(ContainerConstants::TAG_STATEFUL_SERVICE),
                sprintf('Expected %s to be pooled.', $id),
            );
        }
    }

    /**
     * The point of matching on the class: HttpClientPass tags the traced client `kernel.reset`, but
     * DecoratorServicePass hands the tags of a decoration chain to whichever decorator ends up
     * outermost, so by the time this runs the traced client can carry no tags at all.
     */
    public function testATracedClientStrippedOfItsResetTagIsStillPooled(): void
    {
        $container = $this->newContainer();
        $container->register(self::DEBUG_CLIENT_ID, TraceableHttpClient::class)->clearTags();

        $this->process($container);

        self::assertTrue(
            $container->getDefinition(self::DEBUG_CLIENT_ID)->hasTag(ContainerConstants::TAG_STATEFUL_SERVICE),
        );
    }

    /**
     * The rest of the chain is somebody else's business: the transport is pooled through its own
     * `kernel.reset` tag, and nothing here should give it a second one.
     */
    public function testTheClientsAroundItAreLeftAlone(): void
    {
        $container = $this->newContainer();
        $container->register('http_client.transport', CurlHttpClient::class)
            ->addTag('kernel.reset', ['method' => 'reset']);

        $this->process($container);

        self::assertSame(
            [],
            $container->getDefinition('http_client.transport')->getTag(ContainerConstants::TAG_STATEFUL_SERVICE),
        );
    }

    /**
     * A container holds definitions for classes the application cannot load - an optional integration
     * whose package is not installed, a validator whose parent lives behind a suggest. Asking each
     * definition what its class *is* rather than comparing the name autoloads all of them, and the
     * first one that will not load takes the whole compilation down with it.
     */
    public function testADefinitionNamingAnUnloadableClassDoesNotBreakTheCompilation(): void
    {
        $container = $this->newContainer();
        $container->register('some.optional.integration', 'App\\Vendor\\That\\Is\\Not\\Installed');
        $container->register(self::DEBUG_CLIENT_ID, TraceableHttpClient::class);

        $this->process($container);

        self::assertTrue(
            $container->getDefinition(self::DEBUG_CLIENT_ID)->hasTag(ContainerConstants::TAG_STATEFUL_SERVICE),
        );
    }

    public function testAnApplicationWithoutTheHttpClientProfilerIsLeftAlone(): void
    {
        $container = $this->newContainer();

        $this->expectNotToPerformAssertions();

        $this->process($container);
    }

    /**
     * Tagging twice would have StatefulServicesPass read a second, identical tag off the definition -
     * harmless, but the processor should be safe to run over a container it has already seen.
     */
    public function testAClientThatIsAlreadyPooledIsNotTaggedAgain(): void
    {
        $container = $this->newContainer();
        $container->register(self::DEBUG_CLIENT_ID, TraceableHttpClient::class)
            ->addTag(ContainerConstants::TAG_STATEFUL_SERVICE, ['limit' => 5]);

        $this->process($container);

        self::assertSame(
            [['limit' => 5]],
            $container->getDefinition(self::DEBUG_CLIENT_ID)->getTag(ContainerConstants::TAG_STATEFUL_SERVICE),
        );
    }

    /**
     * FrameworkBundle's transport, defined by its interface and built by HttpClient::create(): without a class
     * of its own the Proxifier cannot extend it, and every coroutine shared it.
     */
    public function testTheTransportIsGivenTheClassItWillHave(): void
    {
        $container = $this->newContainer();
        $container->register('http_client.transport', HttpClientInterface::class)
            ->setFactory([HttpClient::class, 'create'])
            ->addTag('kernel.reset', ['method' => 'reset']);

        $this->process($container);

        $transport = $container->getDefinition('http_client.transport');
        self::assertSame(HttpClient::create()::class, $transport->getClass());
        self::assertSame([HttpClient::class, 'create'], $transport->getFactory());
        self::assertTrue($transport->hasTag('kernel.reset'), 'The tag that pools it is left as it was.');
    }

    /**
     * Symfony 8.2 puts the recorder between the transport and the clients above it, and DecoratorServicePass
     * moves the transport's tags to the outer link while the transport itself becomes `<decorator>.inner`.
     * What is built by HttpClient::create() is the one to pool, whatever it is called by then.
     */
    public function testATransportRenamedAndStrippedByDecorationIsStillGivenItsClassAndPooled(): void
    {
        $container = $this->newContainer();
        $container->register('http_client.recorder.inner', HttpClientInterface::class)
            ->setFactory([HttpClient::class, 'create']);

        $this->process($container);

        $transport = $container->getDefinition('http_client.recorder.inner');
        self::assertSame(HttpClient::create()::class, $transport->getClass());
        self::assertTrue($transport->hasTag(ContainerConstants::TAG_STATEFUL_SERVICE));
    }

    /**
     * Symfony 8.2 defines the transport by its concrete class, `new CurlHttpClient([], 6)`, and leaves it under
     * `http_client.recorder.inner` with no tag: it is pooled by its class.
     */
    public function testATransportDefinedByItsOwnClassIsPooled(): void
    {
        $container = $this->newContainer();
        $container->register('http_client.recorder.inner', CurlHttpClient::class)->setArguments([[], 6]);

        $this->process($container);

        self::assertTrue($container->getDefinition('http_client.recorder.inner')->hasTag(
            ContainerConstants::TAG_STATEFUL_SERVICE,
        ));
    }

    public function testATransportDefinedByItsOwnClassThatKeepsItsResetTagIsNotTaggedASecondTime(): void
    {
        $container = $this->newContainer();
        $container->register('http_client.transport', CurlHttpClient::class)
            ->addTag('kernel.reset', ['method' => 'reset']);

        $this->process($container);

        self::assertFalse($container->getDefinition('http_client.transport')->hasTag(
            ContainerConstants::TAG_STATEFUL_SERVICE,
        ));
    }

    public function testATransportThatKeepsItsResetTagIsNotTaggedASecondTime(): void
    {
        $container = $this->newContainer();
        $container->register('http_client.transport', HttpClientInterface::class)
            ->setFactory([HttpClient::class, 'create'])
            ->addTag('kernel.reset', ['method' => 'reset']);

        $this->process($container);

        self::assertFalse($container->getDefinition('http_client.transport')->hasTag(
            ContainerConstants::TAG_STATEFUL_SERVICE,
        ));
    }

    /**
     * A transport the application set up itself - its own factory, or its own class - is its own business.
     */
    public function testATransportTheApplicationDefinedIsLeftAlone(): void
    {
        $container = $this->newContainer();
        $container->register('http_client.transport', HttpClientInterface::class)
            ->setFactory([self::class, 'someOtherFactory']);

        $this->process($container);

        self::assertSame(
            HttpClientInterface::class,
            $container->getDefinition('http_client.transport')->getClass(),
        );
    }

    /**
     * MonologBundle 4 defines `monolog.http_client` by HttpClient::create() whether symfony/http-client is installed
     * or not. Without the component, asking the factory for its class stopped the container from compiling.
     */
    public function testATransportOfAnHttpClientThatIsNotInstalledIsLeftAlone(): void
    {
        $container = $this->newContainer();
        $container->register('monolog.http_client', HttpClientInterface::class)
            ->setFactory([HttpClient::class, 'create']);

        new HttpClientProcessor(static fn(): null => null)->process(
            $container,
            new Proxifier($container, new ClassModificationProcessor($container)),
        );

        $transport = $container->getDefinition('monolog.http_client');
        self::assertSame(HttpClientInterface::class, $transport->getClass());
        self::assertFalse($transport->hasTag(ContainerConstants::TAG_STATEFUL_SERVICE));
    }

    public function testAContainerWithoutAnHttpClientIsLeftAlone(): void
    {
        $container = $this->newContainer();

        $this->process($container);

        self::assertFalse($container->hasDefinition('http_client.transport'));
    }

    private function process(ContainerBuilder $container): void
    {
        new HttpClientProcessor()->process(
            $container,
            new Proxifier($container, new ClassModificationProcessor($container)),
        );
    }

    private function newContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter(ContainerConstants::PARAM_COROUTINES_MAX_SVC_INSTANCES, 20);

        return $container;
    }
}
