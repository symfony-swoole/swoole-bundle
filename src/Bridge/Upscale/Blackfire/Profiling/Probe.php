<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

/**
 * The part of a Blackfire probe the profiler drives: one profile, from enable() to close().
 */
interface Probe
{
    /**
     * Returns false when the probe could not be enabled; getResponseLine() then says why.
     */
    public function enable(): bool;

    public function isEnabled(): bool;

    public function close(): void;

    /**
     * "Blackfire-Response: ..." or "Blackfire-Error: ...", sent back to the client as an X- header.
     */
    public function getResponseLine(): string;
}
