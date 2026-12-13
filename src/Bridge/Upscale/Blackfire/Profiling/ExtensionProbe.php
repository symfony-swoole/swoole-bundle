<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

use BlackfireProbe;

/**
 * The probe of the Blackfire PHP extension.
 */
final readonly class ExtensionProbe implements Probe
{
    public function __construct(private BlackfireProbe $probe) {}

    public function enable(): bool
    {
        return (bool) $this->probe->enable();
    }

    /**
     * The extension answers this for every probe at once: whether any of them is profiling.
     */
    public function isEnabled(): bool
    {
        return (bool) BlackfireProbe::isEnabled();
    }

    public function close(): void
    {
        $this->probe->close();
    }

    public function getResponseLine(): string
    {
        return (string) $this->probe->getResponseLine();
    }
}
