<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\HttpClient;

use Closure;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\ServiceProxifier;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Gives every coroutine its own traced http client, so the profiler's http panel belongs to the
 * request it is shown for.
 *
 * Every call made through a traced client is appended to one ArrayObject on the client itself, and
 * the collector empties it again once it has read it:
 *
 * ```php
 * // request()
 * $this->tracedRequests[] = $tracedRequest;
 * ...
 * // reset()
 * $this->tracedRequests->exchangeArray([]);
 * ```
 *
 * A trace holds the response it produced, and a buffered response holds the `php://temp` its body was
 * read into. So the coroutine whose `kernel.response` gets to HttpClientDataCollector::lateCollect()
 * first drops every other in-flight request's traces - closing buffers those requests are still
 * filling, from a coroutine that does not own them:
 *
 *   FiberViber\ConcurrencyException: Cross-coroutine access detected: [stream_close] php://temp is
 *   owned by coroutine #88 but accessed by coroutine #...
 *
 * with the same conflict reported a moment earlier on the [stream_write] and [stream_flush] that
 * closing the stream flushes. Without fiber_viber watching, the same sharing is silent and shows up
 * instead as a profiler panel listing another request's http calls, or listing none because somebody
 * else's collect ran first.
 *
 * Symfony marks the traced client resettable itself - HttpClientPass registers `.debug.<id>` with a
 * `kernel.reset` tag - and nothing here would be needed if that tag survived. It does not:
 * DecoratorServicePass migrates the tags of every decorator in a chain onto whichever one ends up
 * outermost, so with `http_client` decorated more than once the traced client is left with no tags at
 * all. In a stock Symfony 7 application the tag ends on `http_client.uri_template`, and this bundle
 * pools that and the transport at the bottom of the chain while the traced client in between - the one
 * link that actually accumulates per-request state - stays shared.
 *
 * Which is why this matches on the class rather than on the tag: what a definition is called and what
 * tags it still carries after the decoration chain is resolved are both incidental, but a
 * TraceableHttpClient is a TraceableHttpClient. See the loop for why the class is compared rather
 * than asked about.
 *
 * No resetter has to be named. The class implements ResetInterface, which is StatefulServicesPass's
 * documented fallback for a pooled service that arrives without one, and reset() is exactly the right
 * way to hand the client back: it empties the traces and passes the reset on to the client it wraps.
 *
 * The transport at the bottom of the chain, which the paragraph above counts on being pooled, was not:
 * see makeTheTransportPoolable().
 */
final readonly class HttpClientProcessor implements CompileProcessor
{
    private const array TRANSPORTS = [
        'Symfony\Component\HttpClient\CurlHttpClient',
        'Symfony\Component\HttpClient\NativeHttpClient',
        'Symfony\Component\HttpClient\AmpHttpClient',
    ];

    /**
     * @var Closure(): (class-string<HttpClientInterface>|null)
     */
    private Closure $transportClass;

    /**
     * @param (Closure(): (class-string<HttpClientInterface>|null))|null $transportClass the class HttpClient::create()
     *     returns in this PHP, or null where symfony/http-client is not installed. Only tests pass one: whether the
     *     component is installed cannot be changed inside a test process.
     */
    public function __construct(?Closure $transportClass = null)
    {
        $this->transportClass = $transportClass ?? static fn(): ?string => class_exists(HttpClient::class)
            ? HttpClient::create()::class
            : null;
    }

    public function process(ContainerBuilder $container, ServiceProxifier $proxifier): void
    {
        foreach ($container->getDefinitions() as $definition) {
            // Compared as a string, and never with is_a()'s autoloading form: this runs over every
            // definition in the container, and plenty of them name a class that cannot be loaded in
            // the application being compiled - an optional integration whose package is absent, a
            // validator whose parent lives behind a suggest. Autoloading each one to ask what it is
            // takes the whole compilation down with the first that will not load. Exact comparison
            // loses nothing here, because TraceableHttpClient is final and has no subclass to miss.
            if ($definition->getClass() !== TraceableHttpClient::class) {
                continue;
            }

            if ($definition->hasTag(ContainerConstants::TAG_STATEFUL_SERVICE)) {
                continue;
            }

            $definition->addTag(ContainerConstants::TAG_STATEFUL_SERVICE);
        }

        $this->makeTheTransportPoolable($container);
    }

    /**
     * Gives the transport the class it will actually have, so that it can be pooled.
     *
     * FrameworkBundle defines `http_client.transport` by its interface and builds it with
     * HttpClient::create(), which picks an implementation when it runs - curl when it can. It is tagged
     * `kernel.reset`, so the pool wants it, but a proxy has to extend a class, and the Proxifier skips a
     * service defined by nothing but an interface. So every coroutine shared the one transport, and with it
     * the one curl multi handle every request goes through: CurlHttpClient keeps its state on a
     * CurlClientState, which two coroutines' requests then write at once -
     *
     *   FiberViber\ConcurrencyException: Cross-coroutine access detected: [property_write]
     *   Symfony\Component\HttpClient\Internal\CurlClientState::$lastTimeout is owned by coroutine #12
     *   but accessed by coroutine #14
     *
     * - which, without fiber_viber watching, is one coroutine's timeouts and pushed responses landing on
     * another's requests.
     *
     * The class is what HttpClient::create() returns in the PHP compiling the container, which is the PHP that
     * runs it: the choice depends only on which extensions are loaded. Only a transport defined exactly the
     * way FrameworkBundle defines it is touched; one the application configured itself keeps its own class.
     *
     * Where the `kernel.reset` tag that asks for it to be pooled is no longer on it, it is tagged here instead.
     *
     * Such a definition does not mean symfony/http-client is installed. MonologBundle 4 defines `monolog.http_client`
     * by HttpClient::create() in every application, and the container drops it later as unused where no handler
     * needs it: asking the factory for its class there was a ClassNotFoundError that stopped the container from
     * compiling at all. A
     * definition nothing can build is left as it is.
     */
    private function makeTheTransportPoolable(ContainerBuilder $container): void
    {
        $this->poolTheConcreteTransports($container);

        // Found by how it is built rather than by its id. Symfony 8.2 decorates the transport with the
        // recorder, and DecoratorServicePass then leaves the outer link of the chain with the id
        // `http_client.transport` and the tags, and the transport itself under `http_client.recorder.inner`
        // with none - so the one that has to be pooled is no longer the one carrying the name or the tag.
        foreach ($container->getDefinitions() as $transport) {
            if ($transport->getClass() !== HttpClientInterface::class) {
                continue;
            }

            if ($transport->getFactory() !== [HttpClient::class, 'create']) {
                continue;
            }

            $class = ($this->transportClass)();

            if ($class === null) {
                continue;
            }

            $transport->setClass($class);

            if ($transport->hasTag('kernel.reset') || $transport->hasTag(ContainerConstants::TAG_STATEFUL_SERVICE)) {
                continue;
            }

            $transport->addTag(ContainerConstants::TAG_STATEFUL_SERVICE);
        }
    }

    /**
     * Symfony 8.2 defines the transport by the class it will have - `new CurlHttpClient([], 6)` - rather than by
     * the interface and HttpClient::create(), which the loop above looks for, so it found nothing to pool there: the
     * recorder 8.2 decorates the transport with was pooled, and every coroutine's recorder wrapped the one transport
     * left under `http_client.recorder.inner` with no tag at all. Two coroutines' requests then wrote its
     * CurlClientState at once - $lastTimeout among the rest.
     *
     * A transport is the client holding the connections and the multi handle, whatever its id and however it is
     * built, so a definition of one is pooled by its class. Compared as strings for the reason the loop in
     * process() gives; the three are final.
     */
    private function poolTheConcreteTransports(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $transport) {
            if (!in_array($transport->getClass(), self::TRANSPORTS, true)) {
                continue;
            }

            if ($transport->hasTag('kernel.reset') || $transport->hasTag(ContainerConstants::TAG_STATEFUL_SERVICE)) {
                continue;
            }

            $transport->addTag(ContainerConstants::TAG_STATEFUL_SERVICE);
        }
    }
}
