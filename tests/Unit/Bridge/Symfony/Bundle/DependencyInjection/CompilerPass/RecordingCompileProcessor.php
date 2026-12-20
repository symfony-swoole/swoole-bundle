<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass;

use Assert\Assertion;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\ServiceProxifier;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Writes down its name when it runs, and whether the bundle's own processors had run by then: the event
 * dispatcher is pooled by EventDispatcherProcessor, one of them.
 */
final class RecordingCompileProcessor implements CompileProcessor
{
    /**
     * @var list<string>
     */
    private static array $runs = [];

    private readonly string $name;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        Assertion::keyExists($config, 'name');
        Assertion::string($config['name']);
        $this->name = $config['name'];
    }

    public static function forget(): void
    {
        self::$runs = [];
    }

    /**
     * @return list<string>
     */
    public static function runs(): array
    {
        return self::$runs;
    }

    public function process(ContainerBuilder $container, ServiceProxifier $proxifier): void
    {
        $bundleProcessorsRan = $container->hasDefinition('event_dispatcher.swoole_coop.service_pool');
        self::$runs[] = sprintf(
            '%s (%s)',
            $this->name,
            $bundleProcessorsRan ? 'after the bundle' : 'before the bundle',
        );
    }
}
