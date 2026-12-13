<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire;

use Blackfire\Client;
use Blackfire\Probe;
use Blackfire\Profile\Configuration;
use Swoole\Http\Request;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profile;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler;
use UnexpectedValueException;

/**
 * Profiles a run of requests as one profile: from the request with the GET parameter "profile_start" to the one
 * with "profile_stop".
 */
final class CollectionProfiler implements Profiler
{
    private Probe|null $probe = null;

    public function __construct(private readonly Client $client) {}

    public function start(Request $request): Profile|null
    {
        if ($this->probe === null) {
            if (!isset($request->get['profile_start'])) {
                return null;
            }

            $configuration = new Configuration();
            $configuration->setTitle(sprintf('Collection profile: %s', $request->get['profile_start']));
            $this->probe = $this->client->createProbe($configuration, false);

            if (!$this->probe->enable()) {
                $this->probe = null;

                throw new UnexpectedValueException('Cannot enable Blackfire profiler');
            }
        }

        $stops = isset($request->get['profile_stop']);

        return new CallbackProfile(function () use ($stops): void {
            if (!$stops || $this->probe === null) {
                return;
            }

            $this->client->endProbe($this->probe);
            $this->probe = null;
        });
    }
}
