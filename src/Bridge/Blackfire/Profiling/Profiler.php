<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling;

use Swoole\Http\Request;

/**
 * Decides which requests are profiled, and starts their profiles.
 *
 * BlackfireProfiler, the default, profiles the requests the Blackfire CLI and browser extension send. To decide
 * otherwise, register another implementation as this service.
 */
interface Profiler
{
    /**
     * The started profile of this request, or null when the request is not to be profiled.
     */
    public function start(Request $request): Profile|null;
}
