<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket\Server;

use Assert\Assertion;
use Psr\Container\ContainerInterface;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketHandler;

/**
 * The handler of each path. A handler is made when its path first needs it, in the worker.
 *
 * @internal
 */
final class Handlers
{
    /**
     * @var array<string, WebSocketHandler>
     */
    private array $resolved = [];

    /**
     * @var list<string>
     */
    private readonly array $paths;

    /**
     * @param ContainerInterface $locator the handler services, by path
     * @param array<string, bool> $concurrentByPath every path, and whether its handler takes a connection's
     *                                              messages side by side
     */
    public function __construct(
        private readonly ContainerInterface $locator,
        private readonly array $concurrentByPath,
    ) {
        $this->paths = array_keys($concurrentByPath);
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return $this->paths;
    }

    public function has(string $path): bool
    {
        return isset($this->concurrentByPath[$path]);
    }

    public function isConcurrent(string $path): bool
    {
        return $this->concurrentByPath[$path] ?? false;
    }

    /**
     * The position of a path among the paths, which is what the shared connection table can hold of it.
     */
    public function indexOf(string $path): ?int
    {
        $index = array_search($path, $this->paths, true);

        return $index === false ? null : $index;
    }

    public function pathAt(int $index): ?string
    {
        return $this->paths[$index] ?? null;
    }

    public function get(string $path): WebSocketHandler
    {
        if (isset($this->resolved[$path])) {
            return $this->resolved[$path];
        }

        $handler = $this->locator->get($path);
        Assertion::isInstanceOf(
            $handler,
            WebSocketHandler::class,
            sprintf('The WebSocket handler of path "%s" must implement %s.', $path, WebSocketHandler::class),
        );

        return $this->resolved[$path] = $handler;
    }
}
