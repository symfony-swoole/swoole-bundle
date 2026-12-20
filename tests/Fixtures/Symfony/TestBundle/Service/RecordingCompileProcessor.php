<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\ServiceProxifier;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Records the order in which the compile processors of the container build run.
 */
final class RecordingCompileProcessor implements CompileProcessor
{
    /**
     * @var list<string>
     */
    public static array $processed = [];

    /**
     * @param array{name?: string} $config
     */
    public function __construct(private readonly array $config = []) {}

    public function process(ContainerBuilder $container, ServiceProxifier $proxifier): void
    {
        self::$processed[] = $this->config['name'] ?? self::class;
    }
}
