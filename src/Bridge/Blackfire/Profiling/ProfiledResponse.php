<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling;

use Swoole\Http\Response;

/**
 * The response a profiled request is handled with. It sends through the extension's response it wraps, and
 * stops the profile right before the headers go out, while the profile can still add its own.
 *
 * Its methods take their arguments as they come: Swoole and OpenSwoole declare them differently, and Swoole 6.3
 * differently again, while an override has to accept whatever the installed extension's method does.
 */
final class ProfiledResponse extends Response
{
    private bool $profileStopped = false;

    public function __construct(
        private readonly Response $response,
        private readonly Profile $profile,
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
        $this->stopProfile();

        return $this->response->write(...$arguments);
    }

    public function end(mixed ...$arguments): bool
    {
        $this->stopProfile();

        return $this->response->end(...$arguments);
    }

    public function sendfile(mixed ...$arguments): bool
    {
        $this->stopProfile();

        return $this->response->sendfile(...$arguments);
    }

    /**
     * Stops the profile, unless sending the headers already did.
     */
    public function stopProfile(): void
    {
        if ($this->profileStopped) {
            return;
        }

        $this->profileStopped = true;
        $this->profile->stop($this->response);
    }
}
