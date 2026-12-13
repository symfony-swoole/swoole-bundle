<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling;

use Swoole\Http\Response;

final readonly class BlackfireProfile implements Profile
{
    public function __construct(
        private Probe $probe,
        private bool $enabled,
    ) {}

    public function stop(Response $response): void
    {
        if ($this->enabled) {
            $this->probe->close();
        }

        $line = explode(':', $this->probe->responseLine(), 2);

        if (count($line) !== 2) {
            return;
        }

        // "Blackfire-Response: ..." becomes the X-Blackfire-Response header, "Blackfire-Error: ..." the
        // X-Blackfire-Error one: the client reads its result from there.
        $response->header('x-' . strtolower(trim($line[0])), trim($line[1]));
    }
}
