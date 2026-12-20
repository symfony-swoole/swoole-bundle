<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\Configuration;
use Symfony\Component\Config\Definition\Processor;

#[CoversClass(Configuration::class)]
final class TidewaysConfigurationTest extends TestCase
{
    /**
     * Enabling the profiler without a service name used to leave the key out of the processed config,
     * which failed with a TypeError when the profiler service was created.
     */
    public function testServiceNameDefaultsToWeb(): void
    {
        $config = $this->process(['services' => ['tideways_apm' => ['enabled' => true]]]);

        self::assertSame('web', $config['http_server']['services']['tideways_apm']['service_name']);
    }

    public function testServiceNameIsTrimmed(): void
    {
        $config = $this->process(['services' => ['tideways_apm' => ['enabled' => true, 'service_name' => ' api ']]]);

        self::assertSame('api', $config['http_server']['services']['tideways_apm']['service_name']);
    }

    /**
     * @param array<string, mixed> $httpServer
     * @return array<string, mixed>
     */
    private function process(array $httpServer): array
    {
        return new Processor()->processConfiguration(
            Configuration::fromTreeBuilder(),
            [['http_server' => $httpServer]],
        );
    }
}
