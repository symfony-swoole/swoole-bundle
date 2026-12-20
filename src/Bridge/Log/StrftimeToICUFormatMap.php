<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Log;

use Assert\Assertion;
use DateTimeInterface;
use RuntimeException;

/**
 * Translate a strftime format to an ICU date/time format.
 *
 * This will translate all but %X, %x, and %c, for which there are no ICU
 * equivalents.
 *
 * @see https://www.php.net/strftime for PHP strftime format strings
 * @see https://unicode-org.github.io/icu/userguide/format_parse/datetime/ for ICU Date/Time format strings
 */
final class StrftimeToICUFormatMap
{
    public static function mapStrftimeToICU(string $format, DateTimeInterface $requestTime): string
    {
        $replaced = preg_replace_callback(
            '/(?P<token>%[aAbBcCdDeFgGhHIjklmMpPrRsSTuUVwWxXyYzZ])/',
            self::generateMapCallback($requestTime),
            $format
        );
        Assertion::string($replaced);

        return $replaced;
    }

    /**
     * @return callable(array<array-key, string>):string
     */
    private static function generateMapCallback(DateTimeInterface $requestTime): callable
    {
        return static function (array $matches) use ($requestTime): string {
            Assertion::keyExists($matches, 'token');

            $token = $matches['token'];
            Assertion::string($token);

            return match ($token) {
                '%a' => 'eee',
                '%A' => 'eeee',
                '%b', '%h' => 'MMM',
                '%B' => 'MMMM',
                '%C' => sprintf('%02d', intdiv((int) $requestTime->format('Y'), 100)),
                '%d' => 'dd',
                '%D' => 'MM/dd/yy',
                '%e' => sprintf('%2d', (int) $requestTime->format('j')),
                '%F' => 'y-MM-dd',
                '%g' => sprintf('%02d', (int) $requestTime->format('o') % 100),
                '%G' => $requestTime->format('o'),
                '%H' => 'HH',
                '%I' => 'hh',
                '%j' => 'DDD',
                '%k' => sprintf('%2d', (int) $requestTime->format('G')),
                '%l' => sprintf('%2d', (int) $requestTime->format('g')),
                '%m' => 'MM',
                '%M' => 'mm',
                '%p', '%P' => 'a',
                '%r' => 'hh:mm:ss a',
                '%R' => 'HH:mm',
                '%S' => 'ss',
                '%s' => (string) $requestTime->getTimestamp(),
                '%T' => 'HH:mm:ss',
                '%u' => $requestTime->format('N'),
                '%U' => self::weekOfYear($requestTime, firstDay: 0),
                '%V' => $requestTime->format('W'),
                '%w' => $requestTime->format('w'),
                '%W' => self::weekOfYear($requestTime, firstDay: 1),
                '%y' => 'yy',
                '%Y' => 'y',
                '%z' => 'xx',
                '%Z' => 'z',
                default => throw new RuntimeException(
                    sprintf(
                        'The request time format token "%s" is unsupported; please use ICU Date/Time format codes',
                        $token
                    )
                ),
            };
        };
    }

    /**
     * Week of the year as strftime's %U (weeks start on Sunday, firstDay 0) and %W (on Monday, firstDay 1)
     * count it: the days before the first such day of the year are in week 00.
     */
    private static function weekOfYear(DateTimeInterface $requestTime, int $firstDay): string
    {
        $dayOfYear = (int) $requestTime->format('z');
        $daysSinceFirstDay = ((int) $requestTime->format('w') - $firstDay + 7) % 7;

        return sprintf('%02d', intdiv($dayOfYear + 7 - $daysSinceFirstDay, 7));
    }
}
