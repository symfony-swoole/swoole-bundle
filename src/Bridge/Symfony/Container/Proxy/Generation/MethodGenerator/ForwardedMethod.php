<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\MethodGenerator;

use Laminas\Code\Generator\Exception\InvalidArgumentException;
use Laminas\Code\Generator\PropertyGenerator;
use Laminas\Code\Reflection\MethodReflection;
use ProxyManager\Generator\MethodGenerator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\MethodGenerator\Util\MethodForwarderGenerator;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\PropertyGenerator\AssignedInstancesProperty;

/**
 * Method with additional pre- and post- interceptor logic in the body.
 */
final class ForwardedMethod extends MethodGenerator
{
    /**
     * @throws InvalidArgumentException
     */
    public static function generateMethod(
        MethodReflection $originalMethod,
        PropertyGenerator $servicePoolHolderProperty,
        AssignedInstancesProperty $assignedInstancesProperty,
        string $coroutineIdExpression,
    ): self {
        $method = self::fromReflectionWithoutBodyAndDocBlock($originalMethod);
        $forwardedParams = [];

        foreach ($originalMethod->getParameters() as $parameter) {
            $forwardedParams[] = ($parameter->isVariadic() ? '...' : '') . '$' . $parameter->getName();
        }

        $method->setBody(MethodForwarderGenerator::createForwardedMethodBody(
            $originalMethod->getName() . '(' . implode(', ', $forwardedParams) . ')',
            $servicePoolHolderProperty,
            $assignedInstancesProperty,
            $originalMethod,
            $coroutineIdExpression,
        ));

        return $method;
    }
}
