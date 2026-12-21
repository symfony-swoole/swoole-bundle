<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadataFactory;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Doctrine\Persistence\Mapping\Driver\MappingDriver;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\CoroutinesRegistry;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Entity\Test;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\NoAutowiring\TestEntityProxy;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[CoversClass(CoroutinesRegistry::class)]
final class CoroutinesRegistryTest extends TestCase
{
    /**
     * With coroutines an entity manager is a pool proxy, and asking it for its metadata factory takes an instance
     * from the pool until the coroutine ends. The mapping driver answers without one.
     */
    public function testTheManagerOfAnEntityIsFoundWithoutAskingAnyManagerForItsMetadataFactory(): void
    {
        $default = $this->managerNotToAsk();
        $registry = $this->registry(['default' => $default], ['default' => [Test::class]]);

        self::assertSame($default, $registry->getManagerForClass(Test::class));
    }

    public function testAClassNoManagerMapsHasNoManager(): void
    {
        $registry = $this->registry(['default' => $this->managerNotToAsk()], ['default' => [Test::class]]);

        self::assertNull($registry->getManagerForClass(stdClass::class));
    }

    public function testTheManagerIsTheFirstWhoseDriverMapsTheClass(): void
    {
        $other = $this->managerNotToAsk();
        $registry = $this->registry(
            ['default' => $this->managerNotToAsk(), 'other' => $other],
            ['default' => [], 'other' => [Test::class]],
        );

        self::assertSame($other, $registry->getManagerForClass(Test::class));
    }

    public function testAProxyBelongsToTheManagerOfItsEntity(): void
    {
        $default = $this->managerNotToAsk();
        $registry = $this->registry(['default' => $default], ['default' => [Test::class]]);

        self::assertSame($default, $registry->getManagerForClass(TestEntityProxy::class));
    }

    public function testAnAnonymousClassHasNoManager(): void
    {
        $registry = $this->registry(['default' => $this->managerNotToAsk()], ['default' => [Test::class]]);

        self::assertNull($registry->getManagerForClass((new class {})::class));
    }

    /**
     * Without coroutines DoctrineProcessor does not run, nobody hands the registry the drivers, and it answers as
     * DoctrineBundle's registry does.
     */
    public function testWithoutMappingDriversTheManagersAreAskedAsDoctrineBundleAsksThem(): void
    {
        $metadataFactory = $this->createStub(ClassMetadataFactory::class);
        $metadataFactory->method('isTransient')->willReturn(false);
        $default = $this->createMock(EntityManagerInterface::class);
        $default->expects(self::atLeastOnce())->method('getMetadataFactory')->willReturn($metadataFactory);
        $registry = $this->registry(['default' => $default]);

        self::assertSame($default, $registry->getManagerForClass(Test::class));
    }

    /**
     * @param array<string, EntityManagerInterface> $managers by name
     * @param array<string, list<class-string>>|null $mappedClasses the classes each manager's driver maps, by name
     */
    private function registry(array $managers, ?array $mappedClasses = null): CoroutinesRegistry
    {
        $container = new Container();
        $managerIds = [];

        foreach ($managers as $name => $manager) {
            $managerIds[$name] = sprintf('doctrine.orm.%s_entity_manager', $name);
            $container->set($managerIds[$name], $manager);
        }

        $registry = new CoroutinesRegistry(
            $container,
            ['default' => 'doctrine.dbal.default_connection'],
            $managerIds,
            'default',
            'default',
        );

        if ($mappedClasses !== null) {
            $drivers = [];

            foreach ($mappedClasses as $name => $classes) {
                $drivers[$name] = fn(): MappingDriver => $this->driverMapping($classes);
            }

            $registry->setMappingDrivers(new ServiceLocator($drivers));
        }

        return $registry;
    }

    private function managerNotToAsk(): EntityManagerInterface&MockObject
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::never())->method('getMetadataFactory');

        return $manager;
    }

    /**
     * @param list<class-string> $classes
     */
    private function driverMapping(array $classes): MappingDriver
    {
        return new readonly class ($classes) implements MappingDriver {
            /**
             * @param list<class-string> $classes
             */
            public function __construct(private array $classes) {}

            /**
             * @param class-string $className
             * @param ClassMetadata<object> $metadata
             */
            #[Override]
            public function loadMetadataForClass(string $className, ClassMetadata $metadata): void {}

            /**
             * @return list<class-string>
             */
            #[Override]
            public function getAllClassNames(): array
            {
                return $this->classes;
            }

            /**
             * @param class-string $className
             */
            #[Override]
            public function isTransient(string $className): bool
            {
                return !in_array($className, $this->classes, true);
            }
        };
    }
}
