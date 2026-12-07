<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation;

use Laminas\Code\Reflection\MethodReflection;
use ReflectionMethod;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\MethodGenerator\ForwardedMethod;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\PropertyGenerator\AssignedInstancesProperty;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\PropertyGenerator\ServicePoolProperty;

final readonly class MethodForwarderBuilder
{
    /**
     * @param string $coroutineIdExpression see Swoole::coroutineIdExpression()
     */
    public function __construct(
        private string $coroutineIdExpression,
    ) {}

    public function buildMethodInterceptor(
        ServicePoolProperty $servicePoolHolderProperty,
        AssignedInstancesProperty $assignedInstancesProperty,
    ): callable {
        $coroutineIdExpression = $this->coroutineIdExpression;

        return static fn(ReflectionMethod $method): ForwardedMethod => ForwardedMethod::generateMethod(
            new MethodReflection($method->getDeclaringClass()->getName(), $method->getName()),
            $servicePoolHolderProperty,
            $assignedInstancesProperty,
            $coroutineIdExpression,
        );
    }
}
