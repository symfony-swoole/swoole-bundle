<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling;

use Swoole\Http\Request;

/**
 * Profiles the requests that ask for it with the X-Blackfire-Query header, as the Blackfire CLI and browser
 * extension do.
 */
final readonly class BlackfireProfiler implements Profiler
{
    public function __construct(private ProbeFactory $probeFactory = new ExtensionProbeFactory()) {}

    public function start(Request $request): Profile|null
    {
        $query = $request->header['x-blackfire-query'] ?? '';

        if (!is_string($query) || $query === '') {
            return null;
        }

        $probe = $this->probeFactory->createProbe($query);

        if ($probe === null) {
            return null;
        }

        // A probe that cannot be enabled - another one is profiling, or the query is not valid - still answers
        // with its error, which the Blackfire client shows.
        return new BlackfireProfile($probe, $probe->enable());
    }
}
