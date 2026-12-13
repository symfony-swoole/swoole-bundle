<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire;

use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Probe;

/**
 * Stands in for the Blackfire extension's probe, which needs the extension and an agent to talk to.
 */
final class FakeProbe implements Probe
{
    public const string ERROR = '101 Another probe is already profiling';

    private bool $enabled = false;

    private int $closeCount = 0;

    public function __construct(
        private readonly string $query,
        private readonly bool $enables = true,
    ) {}

    public function enable(): bool
    {
        $this->enabled = $this->enables;

        return $this->enabled;
    }

    public function close(): void
    {
        $this->enabled = false;
        ++$this->closeCount;
    }

    public function responseLine(): string
    {
        return $this->enables
            ? 'Blackfire-Response: ' . self::responseFor($this->query)
            : 'Blackfire-Error: ' . self::ERROR;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function closeCount(): int
    {
        return $this->closeCount;
    }

    /**
     * The X-Blackfire-Response header a profile of this query ends with.
     */
    public static function responseFor(string $query): string
    {
        return 'profiled=' . rawurlencode($query);
    }
}
