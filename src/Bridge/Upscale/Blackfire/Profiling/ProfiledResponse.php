<?php

/**
 * Based on Response\Proxy and Response\Observable of upscale/swoole-reflection 3.2
 * (https://github.com/upscalesoftware/swoole-reflection). Copyright © Upscale Software. Licensed under the
 * Apache License 2.0 (https://www.apache.org/licenses/LICENSE-2.0).
 */

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling;

use Closure;
use Swoole\Http\Response;

/**
 * The response of a profiled request: it is sent by the response it wraps, and it tells the profiler right
 * before the headers go out, while there is still time to add the profile's header to them.
 *
 * The methods take their arguments as they come, because Swoole and OpenSwoole declare them differently -
 * and Swoole 6.3 differently from earlier versions - while an override has to accept whatever the
 * extension's own method does.
 */
final class ProfiledResponse extends Response
{
    private bool $headersSent = false;

    /**
     * @param Closure(): void $beforeHeadersSent
     */
    public function __construct(
        private readonly Response $response,
        private readonly Closure $beforeHeadersSent,
    ) {
        $this->fd = $response->fd;
    }

    public function header(mixed ...$arguments): bool
    {
        $result = $this->response->header(...$arguments);
        $this->header = $this->response->header;

        return $result;
    }

    public function cookie(mixed ...$arguments): bool
    {
        $result = $this->response->cookie(...$arguments);
        $this->cookie = $this->response->cookie;

        return $result;
    }

    public function rawcookie(mixed ...$arguments): bool
    {
        $result = $this->response->rawcookie(...$arguments);
        $this->cookie = $this->response->cookie;

        return $result;
    }

    public function status(mixed ...$arguments): bool
    {
        return $this->response->status(...$arguments);
    }

    public function write(mixed ...$arguments): bool
    {
        $this->sendHeaders();

        return $this->response->write(...$arguments);
    }

    public function end(mixed ...$arguments): bool
    {
        $this->sendHeaders();

        return $this->response->end(...$arguments);
    }

    public function sendfile(mixed ...$arguments): bool
    {
        $this->sendHeaders();

        return $this->response->sendfile(...$arguments);
    }

    private function sendHeaders(): void
    {
        if ($this->headersSent) {
            return;
        }

        $this->headersSent = true;
        ($this->beforeHeadersSent)();
    }
}
