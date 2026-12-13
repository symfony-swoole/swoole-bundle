<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use ZEngine\Reflection\ReflectionMethod;

/**
 * @phpstan-type ContainerMethodInternals array{
 *   type?: string,
 *   key?: string,
 *   key2?: string,
 * }
 */
final readonly class ContainerSourceCodeExtractor
{
    /**
     * @var array<int, string>
     */
    private array $sourceCode;

    public function __construct(string $sourceCode)
    {
        $this->sourceCode = explode(PHP_EOL, $sourceCode);
    }

    /**
     * @return ContainerMethodInternals
     */
    public function getContainerInternalsForMethod(ReflectionMethod $method): array
    {
        $code = $this->getMethodCode($method);
        // `$container`, in the container class as well as in the factory files: Symfony generates its factories
        // as static methods taking the container, which have no `$this`.
        $wasMatched = preg_match(
            '/return \\$container->(?P<type>[a-z]+)\[\'(?P<key>[^\']+)\'\](\[\'(?P<key2>[^\']+)\'\])? \=/',
            $code,
            $matches,
        );

        if (!$wasMatched) {
            return [];
        }

        return $matches;
    }

    public function getMethodCode(ReflectionMethod $method): string
    {
        $startLine = $method->getStartLine() - 1; // it's actually - 1, otherwise you wont get the function() block
        $endLine = $method->getEndLine();
        $length = $endLine - $startLine;

        return implode(PHP_EOL, array_slice($this->sourceCode, $startLine, $length));
    }
}
