<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Log;

use Assert\Assertion;

final readonly class SimpleAccessLogFormatter implements AccessLogFormatter
{
    /**
     * @see http://httpd.apache.org/docs/2.4/mod/mod_log_config.html#examples
     */
    final public const string FORMAT_COMMON = '%h %l %u %t "%r" %>s %b';
    final public const string FORMAT_COMMON_TIME = '%a %l %u %t "%r" %>s %O "%{Referer}i" "%{User-Agent}i" %T %D';
    final public const string FORMAT_COMMON_VHOST = '%v %h %l %u %t "%r" %>s %b';
    final public const string FORMAT_COMBINED = '%h %l %u %t "%r" %>s %b "%{Referer}i" "%{User-Agent}i"';
    final public const string FORMAT_REFERER = '%{Referer}i -> %U';
    final public const string FORMAT_AGENT = '%{User-Agent}i';

    /**
     * @see https://httpd.apache.org/docs/2.4/logs.html#virtualhost
     */
    final public const string FORMAT_VHOST = '%v %l %u %t "%r" %>s %b';

    /**
     * @see https://anonscm.debian.org/cgit/pkg-apache/apache2.git/tree/debian/config-dir/apache2.conf.in#n212
     */
    final public const string FORMAT_COMMON_DEBIAN = '%h %l %u %t “%r” %>s %O';
    final public const string FORMAT_COMBINED_DEBIAN = '%h %l %u %t “%r” %>s %O “%{Referer}i” “%{User-Agent}i”';
    final public const string FORMAT_VHOST_COMBINED_DEBIAN =
        '%v:%p %h %l %u %t “%r” %>s %O “%{Referer}i” “%{User-Agent}i"';

    public function __construct(private string $format = self::FORMAT_COMMON) {}

    /**
     * Transform a log format to the final string to log.
     */
    public function format(AccessLogDataMap $map): string
    {
        $replaced = preg_replace_callback(
            '/%(?:[<>])?(?:([%aABbDfhHklLmpPqrRstTuUvVXIOS])|{([^}]+)}([A-Za-z]))/',
            static fn(array $matches): string => isset($matches[3])
                ? self::formatVariableDirective($map, $matches[3], $matches[2], $matches[0])
                : self::formatConstantDirective($map, $matches[1]),
            $this->format
        );
        Assertion::string($replaced);

        return $replaced;
    }

    private static function formatConstantDirective(AccessLogDataMap $map, string $directive): string
    {
        return (string) match ($directive) {
            '%' => '%',
            'a' => $map->getClientIp(),
            'A' => $map->getLocalIp(),
            'B' => $map->getResponseBodySize('0'),
            'b' => $map->getResponseBodySize('-'),
            'D' => $map->getRequestDuration('us'),
            'f' => $map->getFilename(),
            'h' => $map->getRemoteHostname(),
            'H' => $map->getProtocol(),
            'm' => $map->getMethod(),
            'p' => $map->getPort('canonical'),
            'q' => $map->getQuery(),
            'r' => $map->getRequestLine(),
            's' => $map->getStatus(),
            't' => $map->getRequestTime('begin:%d/%b/%Y:%H:%M:%S %z'),
            'T' => $map->getRequestDuration('s'),
            'u' => $map->getRemoteUser(),
            'U' => $map->getPath(),
            'v' => $map->getHost(),
            'V' => $map->getServerName(),
            'I' => $map->getRequestMessageSize('-'),
            'O' => $map->getResponseMessageSize('-'),
            'S' => $map->getTransferredSize(),
            default => '-',
        };
    }

    private static function formatVariableDirective(
        AccessLogDataMap $map,
        string $directive,
        string $argument,
        string $original,
    ): string {
        return match ($directive) {
            'a' => $map->getClientIp(),
            'C' => $map->getCookie($argument),
            'e' => $map->getEnv($argument),
            'i' => $map->getRequestHeader($argument),
            'o' => $map->getResponseHeader($argument),
            'p' => $map->getPort($argument),
            't' => $map->getRequestTime($argument),
            'T' => $map->getRequestDuration($argument),
            'n', 'P' => '-',
            default => $original,
        };
    }
}
