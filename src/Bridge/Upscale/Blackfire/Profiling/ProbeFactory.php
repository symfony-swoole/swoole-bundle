<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

interface ProbeFactory
{
    /**
     * A probe for the X-Blackfire-Query header of a request, or null when nothing can profile it.
     */
    public function createProbe(string $query): Probe|null;
}
