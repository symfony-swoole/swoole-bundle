<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\Configuration;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\SwooleExtension;
use SwooleBundle\SwooleBundle\Bridge\Tideways\Apm\RequestProfiler;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tideways\Profiler comes from tests/Bridge/Tideways/TidewaysMock.php when the extension is not loaded.
 */
#[CoversClass(Configuration::class)]
#[CoversClass(SwooleExtension::class)]
final class TidewaysApmConfigurationTest extends TestCase
{
    public function testServiceNameDefaultsToWeb(): void
    {
        $config = $this->process(['enabled' => true]);

        self::assertSame('web', $config['http_server']['services']['tideways_apm']['service_name']);
    }

    public function testANullServiceNameIsWeb(): void
    {
        $config = $this->process(['enabled' => true, 'service_name' => null]);

        self::assertSame('web', $config['http_server']['services']['tideways_apm']['service_name']);
    }

    public function testServiceNameIsTrimmed(): void
    {
        $config = $this->process(['enabled' => true, 'service_name' => ' api ']);

        self::assertSame('api', $config['http_server']['services']['tideways_apm']['service_name']);
    }

    public function testTheProfilerGetsWebWhenNoServiceNameIsSet(): void
    {
        $container = $this->load(['enabled' => true]);

        self::assertSame('web', $container->getDefinition(RequestProfiler::class)->getArgument('$serviceName'));
    }

    public function testTheProfilerGetsTheConfiguredServiceName(): void
    {
        $container = $this->load(['enabled' => true, 'service_name' => 'api']);

        self::assertSame('api', $container->getDefinition(RequestProfiler::class)->getArgument('$serviceName'));
    }

    /**
     * @param array<string, mixed> $tidewaysApm
     * @return array<string, mixed>
     */
    private function process(array $tidewaysApm): array
    {
        return new Processor()->processConfiguration(
            Configuration::fromTreeBuilder(),
            [['http_server' => ['services' => ['tideways_apm' => $tidewaysApm]]]],
        );
    }

    /**
     * @param array<string, mixed> $tidewaysApm
     */
    private function load(array $tidewaysApm): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('kernel.logs_dir', sys_get_temp_dir());
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'test');

        new SwooleExtension()->load(
            [['http_server' => ['services' => ['tideways_apm' => $tidewaysApm]]]],
            $container,
        );

        return $container;
    }
}
