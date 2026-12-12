<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Twig\UnwrappingTwigDataCollector;
use Symfony\Bridge\Twig\DataCollector\TwigDataCollector;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Twig\Environment;
use Twig\Extension\ProfilerExtension;
use Twig\Loader\ArrayLoader;
use Twig\Profiler\Profile;

/**
 * Symfony's collector is @final, so the bundle's wraps it: these hold it to answering what Symfony's own
 * would, both as it collected and as the profiler reads it back from storage.
 */
#[CoversClass(UnwrappingTwigDataCollector::class)]
final class UnwrappingTwigDataCollectorTest extends TestCase
{
    public function testItExtendsNoFinalClass(): void
    {
        self::assertSame(DataCollector::class, get_parent_class(UnwrappingTwigDataCollector::class));
    }

    public function testItAnswersWhatSymfonysCollectorDoes(): void
    {
        [$twig, $profile] = $this->renderedTwig();
        $collector = new UnwrappingTwigDataCollector($profile, $twig);
        $symfonys = new TwigDataCollector($profile, $twig);

        $collector->lateCollect();
        $symfonys->lateCollect();

        self::assertSame('twig', $collector->getName());
        self::assertSame($symfonys->getTemplateCount(), $collector->getTemplateCount());
        self::assertSame($symfonys->getTemplates(), $collector->getTemplates());
        self::assertSame($symfonys->getTemplatePaths(), $collector->getTemplatePaths());
        self::assertSame($symfonys->getBlockCount(), $collector->getBlockCount());
        self::assertSame($symfonys->getMacroCount(), $collector->getMacroCount());
        self::assertSame($symfonys->getTime(), $collector->getTime());
        self::assertSame((string) $symfonys->getHtmlCallGraph(), (string) $collector->getHtmlCallGraph());
    }

    public function testItIsReadBackFromStorageAsSymfonysIs(): void
    {
        [$twig, $profile] = $this->renderedTwig();
        $collector = new UnwrappingTwigDataCollector($profile, $twig);
        $collector->lateCollect();
        $symfonys = new TwigDataCollector($profile, $twig);
        $symfonys->lateCollect();

        $stored = unserialize(serialize($collector));
        $symfonysStored = unserialize(serialize($symfonys));

        self::assertInstanceOf(UnwrappingTwigDataCollector::class, $stored);
        self::assertInstanceOf(TwigDataCollector::class, $symfonysStored);
        self::assertSame(2, $stored->getTemplateCount());
        self::assertSame($symfonysStored->getTemplates(), $stored->getTemplates());
        self::assertSame($symfonysStored->getTemplatePaths(), $stored->getTemplatePaths());
        self::assertSame($symfonysStored->getBlockCount(), $stored->getBlockCount());
        self::assertSame($symfonysStored->getTime(), $stored->getTime());
        self::assertEquals($symfonysStored->getProfile(), $stored->getProfile());
    }

    public function testResetForgetsTheRequestAndItsProfile(): void
    {
        [$twig, $profile] = $this->renderedTwig();
        $collector = new UnwrappingTwigDataCollector($profile, $twig);
        $collector->lateCollect();

        $collector->reset();

        self::assertSame([], $profile->getProfiles());
        $collector->lateCollect();
        self::assertSame(0, $collector->getTemplateCount());
    }

    /**
     * @return array{Environment, Profile}
     */
    private function renderedTwig(): array
    {
        $profile = new Profile();
        $twig = new Environment(new ArrayLoader([
            'page.html.twig' => '{% block body %}{% include "part.html.twig" %}{% endblock %}',
            'part.html.twig' => 'part',
        ]));
        $twig->addExtension(new ProfilerExtension($profile));
        $twig->render('page.html.twig');

        return [$twig, $profile];
    }
}
