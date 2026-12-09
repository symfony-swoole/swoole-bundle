<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\ResetMethods;
use UnexpectedValueException;

#[CoversClass(ResetMethods::class)]
final class ResetMethodsTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string|null}>
     */
    public static function provideServicesResetterEntries(): iterable
    {
        // what ResettableServicePass writes up to Symfony 8.1
        yield '8.1: a method' => [['reset'], 'reset'];
        yield '8.1: an optional method' => [['?reset'], '?reset'];
        yield '8.1: the first of several methods' => [['resetGlobals', 'reset'], 'resetGlobals'];
        yield '8.1: a bare name' => ['reset', 'reset'];

        // what it writes from Symfony 8.2 on
        yield '8.2: a method' => [[['reset', false, null]], 'reset'];
        yield '8.2: an optional method' => [[['reset', true, null]], '?reset'];
        yield '8.2: a method also flagged on shutdown' => [[['reset', true, 'flag']], '?reset'];
        yield '8.2: a method run only on shutdown' => [[['shutdown', true, 'only']], null];
        yield '8.2: a shutdown-only method ahead of a reset one' => [
            [['close', false, 'only'], ['reset', false, null]],
            'reset',
        ];

        // DoctrineProcessor adds a plain name next to the triples Symfony 8.2 wrote for everything else
        yield 'a plain name among triples' => [['reset'], 'reset'];
    }

    #[DataProvider('provideServicesResetterEntries')]
    public function testTheMethodResettingAServiceBetweenRequestsIsReadFromEitherShape(
        mixed $methods,
        ?string $expected,
    ): void {
        self::assertSame($expected, ResetMethods::betweenRequests('some.service', $methods));
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function provideAllServicesResetterEntries(): iterable
    {
        yield '8.1: several methods' => [['resetGlobals', '?reset'], ['resetGlobals', '?reset']];
        yield '8.1: a bare name' => ['reset', ['reset']];

        yield '8.2: several methods, one only on shutdown' => [
            [['describe', false, null], ['close', true, 'only'], ['reset', true, 'flag']],
            ['describe', '?reset'],
        ];

        yield '8.2: only on shutdown' => [[['shutdown', true, 'only']], []];
        yield 'a plain name among triples' => [[['describe', false, null], 'reset'], ['describe', 'reset']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideAllServicesResetterEntries')]
    public function testEveryMethodRunBetweenRequestsIsReadFromEitherShape(mixed $methods, array $expected): void
    {
        self::assertSame($expected, ResetMethods::allBetweenRequests('some.service', $methods));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideUnknownShapes(): iterable
    {
        yield 'null' => [null];
        yield 'a number' => [[1]];
        yield 'a triple without its optional flag' => [[['reset']]];
        yield 'a triple whose name is not a string' => [[[1, false, null]]];
    }

    /**
     * Guessing at a shape this was not written for would leave a pooled service without its resetter, and
     * that only ever shows up as state leaking from one request into the next.
     */
    #[DataProvider('provideUnknownShapes')]
    public function testAShapeItDoesNotKnowIsRefusedNamingTheService(mixed $methods): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageMatches('/"some\.service"/');

        ResetMethods::betweenRequests('some.service', $methods);
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, bool}>
     */
    public static function provideKernelResetTags(): iterable
    {
        yield 'a method' => [[['method' => 'reset']], true];
        yield 'a method flagged on shutdown' => [[['method' => 'reset', 'on_shutdown' => 'flag']], true];
        yield 'a method run only on shutdown' => [[['method' => 'close', 'on_shutdown' => 'only']], false];
        yield 'a shutdown-only method next to a reset one' => [
            [['method' => 'close', 'on_shutdown' => 'only'], ['method' => 'reset']],
            true,
        ];
    }

    /**
     * @param array<array<string, mixed>> $tags
     */
    #[DataProvider('provideKernelResetTags')]
    public function testOnlyATagRunningBetweenRequestsMakesAServiceResettable(array $tags, bool $expected): void
    {
        self::assertSame($expected, ResetMethods::tagsResetBetweenRequests($tags));
    }
}
