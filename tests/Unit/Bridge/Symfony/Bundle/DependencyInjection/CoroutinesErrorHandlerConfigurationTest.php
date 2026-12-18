<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\SwooleExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * With coroutines on, SwooleBundle::boot() installs swoole_bundle.error_handler.symfony_error_handler as the process's
 * error and exception handler. Only the `symfony` exception handler type used to register it, so a server with
 * coroutines and any other type did not boot.
 */
#[CoversClass(SwooleExtension::class)]
final class CoroutinesErrorHandlerConfigurationTest extends TestCase
{
    private const string ERROR_HANDLER = 'swoole_bundle.error_handler.symfony_error_handler';

    /**
     * @return iterable<string, array{string}>
     */
    public static function exceptionHandlerTypes(): iterable
    {
        foreach (['auto', 'json', 'production', 'symfony'] as $type) {
            yield $type => [$type];
        }
    }

    #[DataProvider('exceptionHandlerTypes')]
    public function testCoroutinesHaveTheErrorHandlerWhateverTheExceptionHandler(string $type): void
    {
        $container = $this->load($type, coroutinesEnabled: true);

        self::assertTrue($container->hasDefinition(self::ERROR_HANDLER));
        self::assertTrue(
            $container->getDefinition(self::ERROR_HANDLER)->isPublic(),
            'SwooleBundle::boot() gets it from the compiled container.',
        );
    }

    public function testWithoutCoroutinesOnlyTheSymfonyExceptionHandlerRegistersIt(): void
    {
        self::assertFalse($this->load('json', coroutinesEnabled: false)->hasDefinition(self::ERROR_HANDLER));
        self::assertTrue($this->load('symfony', coroutinesEnabled: false)->hasDefinition(self::ERROR_HANDLER));
    }

    private function load(string $exceptionHandlerType, bool $coroutinesEnabled): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('kernel.logs_dir', sys_get_temp_dir());
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'test');

        new SwooleExtension()->load([[
            'http_server' => [
                'exception_handler' => [
                    'type' => $exceptionHandlerType,
                ],
            ],
            'platform' => [
                'coroutines' => [
                    'enabled' => $coroutinesEnabled,
                ],
            ],
        ]], $container);

        return $container;
    }
}
