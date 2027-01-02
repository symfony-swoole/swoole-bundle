<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\WebSocket;

/**
 * Where the test handlers write what they were told, a line a call, for a test to read back: the calls that
 * have no client left to answer - onClose() above all.
 */
final readonly class EventJournal
{
    public function __construct(private string $file) {}

    public function record(string ...$fields): void
    {
        file_put_contents($this->file, implode(' ', $fields) . "\n", FILE_APPEND | LOCK_EX);
    }
}
