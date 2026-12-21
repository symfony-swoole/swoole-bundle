<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Doctrine;

use Assert\Assertion;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\Persistence\Mapping\Driver\MappingDriver;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\Proxy;
use Override;
use Psr\Container\ContainerInterface;
use ReflectionClass;

/**
 * DoctrineBundle's registry, finding the entity manager of a class without taking one from a coroutine pool.
 *
 * DoctrineBundle's registry tells which entity manager maps a class by asking each manager's metadata factory.
 * With coroutines each entity manager is a pool proxy, and that call takes an instance from the pool, which the
 * coroutine then keeps until it ends. Symfony's EntityValueResolver asks about the class of each service argument
 * of a controller, so those requests held an entity manager, whether they used Doctrine or not, and the pool's
 * limit (doctrine_processor_config) capped the concurrency of the whole application. The mapping driver gives the
 * metadata factory's answer and belongs to no coroutine.
 *
 * DoctrineProcessor puts this class in place of DoctrineBundle's own and hands it the mapping drivers. A registry
 * of the application's own can extend this class to get the same.
 */
class CoroutinesRegistry extends Registry // phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal
{
    private ?ContainerInterface $mappingDrivers = null;

    /**
     * @param ContainerInterface $mappingDrivers the mapping driver of each entity manager, by the manager's name
     */
    public function setMappingDrivers(ContainerInterface $mappingDrivers): void
    {
        $this->mappingDrivers = $mappingDrivers;
    }

    #[Override]
    public function getManagerForClass(string $class): ?ObjectManager
    {
        if ($this->mappingDrivers === null) {
            return parent::getManagerForClass($class);
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isAnonymous()) {
            return null;
        }

        if ($reflection->implementsInterface(Proxy::class)) {
            $parentClass = $reflection->getParentClass();

            if ($parentClass === false) {
                return null;
            }

            $class = $parentClass->getName();
        }

        foreach ($this->getManagerNames() as $name => $serviceId) {
            $driver = $this->mappingDrivers->get($name);
            Assertion::isInstanceOf($driver, MappingDriver::class);

            if ($driver->isTransient($class)) {
                continue;
            }

            $manager = $this->getService($serviceId);
            Assertion::isInstanceOf($manager, ObjectManager::class);

            return $manager;
        }

        return null;
    }
}
