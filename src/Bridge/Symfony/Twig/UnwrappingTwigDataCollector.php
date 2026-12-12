<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Twig;

use Override;
use ReflectionClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ContextualProxy;
use Symfony\Bridge\Twig\DataCollector\TwigDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;
use Throwable;
use Twig\Environment;
use Twig\Markup;
use Twig\Profiler\Profile;

/**
 * Stores the profiling tree under the class it was collected from, not the proxy it was reached through.
 *
 * Symfony's collector keeps the profile for the toolbar as a serialized string, written at the end of the
 * request it belongs to and read back by whichever later request renders the panel:
 *
 * ```php
 * public function lateCollect(): void
 * {
 *     $this->data['profile'] = serialize($this->profile);
 * ```
 * ```php
 * public function getProfile(): Profile
 * {
 *     return $this->profile ??= unserialize($this->data['profile'], ['allowed_classes' => [Profile::class]]);
 * ```
 *
 * Pooled, the profile it is handed is a proxy, and serialize() writes the class of the object it is given -
 * no magic method gets a say in that. The allow list names one class and one class only, so the payload
 * comes back as __PHP_Incomplete_Class and assigning it to the collector's typed property is a fatal.
 *
 * Widening the allow list would be answering it in the wrong place: the payload outlives the worker that
 * wrote it, and a proxy class is only loadable by a worker whose generated proxies still carry the same
 * name. Handing Symfony's collector the instance the proxy stands for keeps the stored profile exactly what
 * Symfony expects to read - loadable by any process, whether the bundle is running or not.
 *
 * Symfony's collector is @final, so this one wraps it rather than extending it: at the end of the request it
 * makes one over the unwrapped profile, lets it collect - the template path walk stays Symfony's - and keeps
 * the data it collected; what the panel asks of it is answered by one of Symfony's read back from that data,
 * as the profiler reads a stored collector. SymfonyProfilerTest renders the toolbar end to end.
 */
final class UnwrappingTwigDataCollector extends DataCollector implements LateDataCollectorInterface
{
    /**
     * Symfony's collector the getters ask: the one that collected, or one read back from the data.
     * DataCollector serializes the data alone, so a stored collector has none until it is asked.
     */
    private ?TwigDataCollector $collected = null;

    public function __construct(
        private readonly Profile $profile,
        private readonly ?Environment $twig = null,
    ) {}

    public function collect(Request $request, Response $response, ?Throwable $exception = null): void
    {
        // nothing to collect before the response is sent: the profile is complete only in lateCollect()
    }

    public function lateCollect(): void
    {
        $collector = new TwigDataCollector($this->unwrappedProfile(), $this->twig);
        $collector->lateCollect();

        $this->data = $collector->__serialize()['data'];
        $this->collected = $collector;
    }

    #[Override]
    public function reset(): void
    {
        $this->profile->reset();
        $this->collected = null;
        $this->data = [];
    }

    public function getTime(): float
    {
        return $this->collected()->getTime();
    }

    public function getTemplateCount(): int
    {
        return $this->collected()->getTemplateCount();
    }

    /**
     * @return array<string, string>
     */
    public function getTemplatePaths(): array
    {
        return $this->collected()->getTemplatePaths();
    }

    /**
     * @return array<string, int>
     */
    public function getTemplates(): array
    {
        return $this->collected()->getTemplates();
    }

    public function getBlockCount(): int
    {
        return $this->collected()->getBlockCount();
    }

    public function getMacroCount(): int
    {
        return $this->collected()->getMacroCount();
    }

    public function getHtmlCallGraph(): Markup
    {
        return $this->collected()->getHtmlCallGraph();
    }

    public function getProfile(): Profile
    {
        return $this->collected()->getProfile();
    }

    public function getName(): string
    {
        return 'twig';
    }

    private function unwrappedProfile(): Profile
    {
        // Profile is declared final, so nothing can implement ContextualProxy as far as static analysis
        // is concerned - the proxy generator strips final off the class it extends. Left unpooled, the
        // profile is a plain one.
        // @phpstan-ignore instanceof.alwaysFalse
        if (!$this->profile instanceof ContextualProxy) {
            return $this->profile;
        }

        // @phpstan-ignore-next-line
        return $this->profile->getContextualObject();
    }

    private function collected(): TwigDataCollector
    {
        if ($this->collected !== null) {
            return $this->collected;
        }

        // as the profiler reads a stored collector: no constructor, the data alone
        $collector = new ReflectionClass(TwigDataCollector::class)->newInstanceWithoutConstructor();
        $collector->__unserialize(['data' => $this->data]);

        return $this->collected = $collector;
    }
}
