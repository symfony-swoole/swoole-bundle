<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling;

/**
 * What BlackfireProfile needs of a Blackfire probe.
 */
interface Probe
{
    /**
     * Returns false when the probe could not be enabled; responseLine() then says why.
     */
    public function enable(): bool;

    public function close(): void;

    /**
     * "Blackfire-Response: ..." after a profile, "Blackfire-Error: ..." when there is none.
     */
    public function responseLine(): string;
}
