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
     *
     * One pass over the format, so that the argument of a %{...}X directive - the strftime format of
     * %{...}t above all - is never read for directives of its own, and so that a value written into the
     * log, such as the requested path, is never read for directives either.
     */
    public function format(AccessLogDataMap $map): string
    {
        $replaced = preg_replace_callback(
            '/%(?:[<>])?(?:{([^}]+)}([aCeinopPtT])|([%aABbDfhHklLmpPqrRstTuUvVXIOS]))/',
            fn(array $matches): string => $matches[3] !== null
                ? $this->replaceConstantDirective($matches[3], $map)
                : $this->replaceVariableDirective((string) $matches[1], (string) $matches[2], $map),
            $this->format,
            flags: PREG_UNMATCHED_AS_NULL,
        );
        Assertion::string($replaced);

        return $replaced;
    }

    private function replaceConstantDirective(string $directive, AccessLogDataMap $map): string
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

    private function replaceVariableDirective(string $argument, string $directive, AccessLogDataMap $map): string
    {
        return match ($directive) {
            'a' => $map->getClientIp(),
            'C' => $map->getCookie($argument),
            'e' => $map->getEnv($argument),
            'i' => $map->getRequestHeader($argument),
            'o' => $map->getResponseHeader($argument),
            'p' => $map->getPort($argument),
            't' => $map->getRequestTime($argument),
            'T' => $map->getRequestDuration($argument),
            default => '-',
        };
    }
}
