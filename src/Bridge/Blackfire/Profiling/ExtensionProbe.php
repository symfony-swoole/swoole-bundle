<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling;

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

    public function close(): void
    {
        $this->probe->close();
    }

    public function responseLine(): string
    {
        return (string) $this->probe->getResponseLine();
    }
}
