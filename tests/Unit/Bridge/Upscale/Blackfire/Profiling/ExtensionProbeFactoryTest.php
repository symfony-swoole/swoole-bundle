<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Upscale\Blackfire\Profiling;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\ExtensionProbe;
use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\ExtensionProbeFactory;

final class ExtensionProbeFactoryTest extends TestCase
{
    public function testWithoutTheExtensionThereIsNoProbe(): void
    {
        if (extension_loaded('blackfire')) {
            self::markTestSkipped('The Blackfire extension is loaded.');
        }

        self::assertNull(new ExtensionProbeFactory()->createProbe('signature=abc'));
    }

    #[RequiresPhpExtension('blackfire')]
    public function testWithTheExtensionTheProbeIsItsProbe(): void
    {
        self::assertInstanceOf(ExtensionProbe::class, new ExtensionProbeFactory()->createProbe('signature=abc'));
    }
}
