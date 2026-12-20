<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\MethodGenerator\Util;

use Laminas\Code\Generator\PropertyGenerator;
use ProxyManager\Generator\Util\ProxiedMethodReturnExpression;
use ReflectionMethod;
use ReflectionNamedType;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\PropertyGenerator\AssignedInstancesProperty;

/**
 * Utility to service pool method interceptor.
 */
final class MethodForwarderGenerator
{
    private const string TEMPLATE = <<<'PHP'
                $wrapped = {{$assignedInstance}}
                    ?? $this->{{$servicePoolHolderName}}->get();
                $returnValue = $wrapped->{{$forwardedMethodCall}};

                {{$returnExpression}}
        PHP;

    /**
     * The proxy reads the coroutine's instance off the pool's assigned instances, which it holds itself (see
     * AssignedInstancesProperty), and calls get() only when it has none yet, which is a coroutine's first call. The
     * coroutine id comes from the Swoole adapter's expression, so the engine's own class is called directly, with no
     * method call in between.
     *
     * @param string $forwardedMethodCall the call to the proxied method
     * @param string $coroutineIdExpression PHP expression evaluating to the running coroutine's id
     */
    public static function createForwardedMethodBody(
        string $forwardedMethodCall,
        PropertyGenerator $servicePoolHolder,
        AssignedInstancesProperty $assignedInstances,
        ?ReflectionMethod $originalMethod,
        string $coroutineIdExpression,
    ): string {
        $servicePoolHolderName = $servicePoolHolder->getName();

        // Check if method returns static or self
        $returnExpression = self::generateReturnExpression($originalMethod);

        $replacements = [
            '{{$forwardedMethodCall}}' => $forwardedMethodCall,
            '{{$returnExpression}}' => $returnExpression,
            '{{$servicePoolHolderName}}' => $servicePoolHolderName,
            '{{$assignedInstance}}' => $assignedInstances->lookup($coroutineIdExpression),
        ];

        return str_replace(array_keys($replacements), $replacements, self::TEMPLATE);
    }

    private static function generateReturnExpression(?ReflectionMethod $originalMethod): string
    {
        if ($originalMethod === null) {
            return ProxiedMethodReturnExpression::generate('$returnValue', null);
        }

        // A destructor declares no return type, so it would get `return $returnValue;` - which PHP 8.6 deprecates as
        // it compiles the proxy. A deprecation raised there is handled while the proxy's class is not yet defined: if
        // handling it needs that very proxy (a logger's handler, say), the class is not found and the kernel fails.
        if ($originalMethod->isDestructor()) {
            return 'return;';
        }

        $returnType = $originalMethod->getReturnType();

        // Check if return type is 'static' or 'self'
        if ($returnType instanceof ReflectionNamedType) {
            $typeName = $returnType->getName();

            if ($typeName === 'static') {
                // Return $this (the proxy) instead of $returnValue (the wrapped object)
                // This ensures the proxy is returned when the method returns static/self
                return 'return $this;';
            }
        }

        // Default behavior for other return types
        return ProxiedMethodReturnExpression::generate('$returnValue', $originalMethod);
    }
}
