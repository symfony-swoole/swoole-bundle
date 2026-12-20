<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\MethodGenerator;

use Laminas\Code\Generator\Exception\InvalidArgumentException;
use Laminas\Code\Generator\ParameterGenerator;
use Laminas\Code\Generator\PropertyGenerator;
use ProxyManager\Generator\MethodGenerator;
use ReflectionClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\PropertyGenerator\AssignedInstancesProperty;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\UnsetProperties;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePool;

/**
 * The `staticProxyConstructor` implementation for lazy loading proxies.
 */
final class StaticProxyConstructor extends MethodGenerator
{
    /**
     * Static constructor.
     *
     * @template T of object
     * @param ReflectionClass<T> $originalClass
     * @throws InvalidArgumentException
     */
    public function __construct(
        PropertyGenerator $servicePoolProperty,
        AssignedInstancesProperty $assignedInstancesProperty,
        ReflectionClass $originalClass,
    ) {
        parent::__construct('staticProxyConstructor', [], self::FLAG_PUBLIC | self::FLAG_STATIC);

        $servicePoolParameter = new ParameterGenerator('servicePool', ServicePool::class);
        $servicePoolParameter->omitDefaultValue();
        $this->setParameter($servicePoolParameter);

        $this->setDocBlock(
            sprintf("Constructor for lazy initialization\n\n@param %s<object> \$servicePool", ServicePool::class)
        );
        $this->setBody(
            'static $reflection;' . "\n\n"
            . '$reflection = $reflection ?? new \ReflectionClass(__CLASS__);' . "\n"
            . '$instance   = $reflection->newInstanceWithoutConstructor();' . "\n\n"
            . UnsetProperties::generateSnippet($originalClass, 'instance')
            . '$instance->' . $servicePoolProperty->getName() . ' = $servicePool;' . "\n"
            . $assignedInstancesProperty->assignFrom('$instance', '$servicePool') . "\n\n"
            . 'return $instance;'
        );
        $this->setReturnType('object');
    }
}
