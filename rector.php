<?php

declare(strict_types=1);

use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php80\Rector\ClassMethod\AddParamBasedOnParentClassMethodRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\Php84\Rector\Foreach_\ForeachToArrayAnyRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withPhpSets(php84: true)
    ->withSkip([
        // a loop that returns as soon as it finds a match reads better than array_any() with a closure
        ForeachToArrayAnyRector::class,
        // judges calls by the extension stubs and the newest Doctrine: it would drop Timer::clear()'s timer id
        // and the argument the Doctrine ORM 2 branch passes on
        RemoveExtraParametersRector::class,
        // also rewrites callables that are compared rather than called, and a closure never equals the array
        // Symfony stores a factory as
        ArrayToFirstClassCallableRector::class,
        // service proxies unset the properties they inherit, which PHP refuses for a readonly one: what may be
        // readonly is decided per class, and phpcs:ignore marks the classes that must not be
        ReadOnlyClassRector::class,
        ReadOnlyPropertyRector::class,
        // a first-class callable resolves the function when it is made, an arrow function only when it is called:
        // swoole_version(...) fails on OpenSwoole, where the arrow function is never called
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class,
        // the class names left as strings are of optional or version-dependent classes, which may not be installed
        StringClassNameToClassConstantRector::class,
    ])
    ->withSkip([
        // the fixture declares its hooked property apart from the constructor, as Symfony's kernel does
        ClassPropertyAssignToConstructorPromotionRector::class => [
            __DIR__ . '/tests/Unit/Bridge/Symfony/Container/Proxy/HookedPropertyHolder.php',
        ],
        // its methods take their arguments as they come, so that they override Swoole's and OpenSwoole's
        // differing signatures alike: copying the parameters of the installed stubs breaks the other extension
        AddParamBasedOnParentClassMethodRector::class => [
            __DIR__ . '/src/Bridge/Upscale/Blackfire/Profiling/ProfiledResponse.php',
        ],
    ])
    ->withTypeCoverageLevel(0)
    ->withDeadCodeLevel(0)
    ->withCodeQualityLevel(0);
