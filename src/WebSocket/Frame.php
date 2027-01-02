<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket;

/**
 * A whole message: the engine joins a fragmented one before a handler sees it.
 */
final readonly class Frame
{
    public function __construct(
        private string $data,
        private bool $binary = false,
    ) {}

    public static function text(string $data): self
    {
        return new self($data, false);
    }

    public static function binary(string $data): self
    {
        return new self($data, true);
    }

    public function data(): string
    {
        return $this->data;
    }

    public function isBinary(): bool
    {
        return $this->binary;
    }

    public function isText(): bool
    {
        return !$this->binary;
    }
}
