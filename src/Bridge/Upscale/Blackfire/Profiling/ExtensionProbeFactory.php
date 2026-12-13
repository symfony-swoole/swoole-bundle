<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

use BlackfireProbe;

/**
 * Probes of the Blackfire PHP extension. Without the extension there is nothing to profile with, so a
 * request asking for a profile is served as if it had not asked.
 */
final readonly class ExtensionProbeFactory implements ProbeFactory
{
    public function createProbe(string $query): Probe|null
    {
        if (!class_exists(BlackfireProbe::class)) {
            return null;
        }

        return new ExtensionProbe(new BlackfireProbe($query));
    }
}
