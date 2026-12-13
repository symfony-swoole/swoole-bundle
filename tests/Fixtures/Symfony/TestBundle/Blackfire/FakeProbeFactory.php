<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire;

use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\ProbeFactory;

final class FakeProbeFactory implements ProbeFactory
{
    /**
     * @var list<FakeProbe>
     */
    private array $probes = [];

    public function __construct(private readonly bool $probesEnable = true) {}

    public function createProbe(string $query): FakeProbe
    {
        $probe = new FakeProbe($query, $this->probesEnable);
        $this->probes[] = $probe;

        return $probe;
    }

    /**
     * @return list<FakeProbe>
     */
    public function probes(): array
    {
        return $this->probes;
    }
}
