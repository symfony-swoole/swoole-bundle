<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Log;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\Log\StrftimeToICUFormatMap;

final class StrftimeToICUFormatMapTest extends TestCase
{
    public function testPatternsUsedInAccessLogFormatter(): void
    {
        $this->assertSame(
            'dd/MMM/y:HH:mm:ss xx',
            StrftimeToICUFormatMap::mapStrftimeToICU('%d/%b/%Y:%H:%M:%S %z', new DateTimeImmutable('now'))
        );
    }

    /**
     * The tokens that ICU has no pattern for come out as their value at that moment, 2023-11-14 22:13:20 UTC.
     */
    public function testMapsEverySupportedToken(): void
    {
        $this->assertSame(
            'eee eeee MMM MMMM 20 dd MM/dd/yy 14 y-MM-dd 23 2023 MMM HH hh DDD 22 10 MM mm a a '
            . 'hh:mm:ss a HH:mm ss 1700000000 HH:mm:ss 2 46 2 46 46 yy y xx z',
            StrftimeToICUFormatMap::mapStrftimeToICU(
                '%a %A %b %B %C %d %D %e %F %g %G %h %H %I %j %k %l %m %M %p %P %r %R %S %s '
                . '%T %u %U %w %W %V %y %Y %z %Z',
                new DateTimeImmutable('@1700000000')
            )
        );
    }

    public function testDoesNotReplaceICUFormats(): void
    {
        $this->assertSame(
            'dd/MMM/y:HH:mm:ss xx',
            StrftimeToICUFormatMap::mapStrftimeToICU('dd/MMM/y:HH:mm:ss xx', new DateTimeImmutable('now'))
        );
    }

    /**
     * @return array<string, array<string>>
     */
    public static function unsupportedFormats(): array
    {
        return [
            '%c' => ['%c'],
            '%x' => ['%x'],
            '%X' => ['%X'],
        ];
    }

    #[DataProvider('unsupportedFormats')]
    public function testRaisesExceptionForUnsupportedFormats(string $format): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsupported');
        StrftimeToICUFormatMap::mapStrftimeToICU($format, new DateTimeImmutable('now'));
    }
}
