<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling;

use Swoole\Http\Response;

/**
 * The profile of one request.
 */
interface Profile
{
    /**
     * Ends the profile. It is called once: right before the response sends its headers, so that the profile can
     * still add some, or after the request when the response sent nothing.
     */
    public function stop(Response $response): void;
}
