# Write access logs

The bundle can write one log line for every request the server answers. It writes the line to the Monolog channel
`swoole.access_log`, so you choose where the lines go with an ordinary Monolog handler. You choose what a line
contains with the directives of Apache's
[`mod_log_config`](https://httpd.apache.org/docs/2.4/mod/mod_log_config.html#formats).

The bundle writes the line on Symfony's `kernel.terminate` event, after the response is sent. A sub-request does
not get a line of its own.

## Before you start

You need the following:

- MonologBundle (`symfony/monolog-bundle`). The bundle gets the channel's logger through the `monolog.logger` tag.
- The `intl` extension, if the format contains `%t` or `%{FORMAT}t` with a date pattern. The default format
  contains `%t`. The bundle formats those times with PHP's `IntlDateFormatter`.

> [!WARNING]
> In version 0.37.1 and earlier, the access log also needs `webmozart/assert`, which the bundle does not
> require. Without it, the worker stops with the fatal error `Class "Webmozart\Assert\Assert" not found` on every
> request. Install the package until you upgrade to a release that contains
> [the fix](https://github.com/symfony-swoole/swoole-bundle/pull/504):
>
> ```bash
> composer require webmozart/assert
> ```

## Turn on the access log

1. Turn on the access log, and let the bundle register a line formatter for it:

    ```yaml
    # config/packages/swoole.yaml
    swoole:
      http_server:
        services:
          access_log:
            enabled: true
            register_monolog_formatter_service: true
    ```

2. Add a Monolog handler for the `swoole.access_log` channel. This example writes the lines to standard output:

    ```yaml
    # config/packages/monolog.yaml
    monolog:
      channels: ['swoole.access_log']
      handlers:
        swoole_access_log:
          type: stream
          path: 'php://stdout'
          level: info
          channels: ['swoole.access_log']
          formatter: monolog.formatter.line.swoole.access_log
    ```

3. If your other handlers take every channel, exclude the access log from them. Otherwise they write each
   line a second time:

    ```yaml
    # config/packages/monolog.yaml
    monolog:
      handlers:
        main:
          # ...
          channels: ['!swoole.access_log']
    ```

4. Restart the server.

Each request now writes one line at the `info` level. With the default format, a line looks like this:

```
127.0.0.1 - - [20/Dec/2026:10:04:05 +0000] "GET /hello HTTP/1.1" 200 12 [] []
```

The two `[]` at the end are the record's empty `context` and `extra`.

## Change the line formatter

When `swoole.http_server.services.access_log.register_monolog_formatter_service` is `true`, the bundle registers a
Monolog `LineFormatter`. Two settings change it:

| Setting | Default | What it changes |
| --- | --- | --- |
| `swoole.http_server.services.access_log.monolog_formatter_service_name` | `monolog.formatter.line.swoole.access_log` | The service id of the formatter |
| `swoole.http_server.services.access_log.monolog_formatter_format` | `"%%message%% %%context%% %%extra%%\n"` | The `$format` argument of the formatter |

Double every `%` in `monolog_formatter_format`. The container reads a single `%` as the start of a parameter
name.

If you want a formatter of your own, leave `register_monolog_formatter_service` off and name your formatter in the
handler.

## Choose the format of a line

Set the format in `swoole.http_server.services.access_log.format`. If you leave it out, the bundle uses Apache's
common log format, `%h %l %u %t "%r" %>s %b`.

```yaml
# config/packages/swoole.yaml
swoole:
  http_server:
    services:
      access_log:
        enabled: true
        format: '%a %t "%r" %>s %b %{ms}T'
```

The class `SwooleBundle\SwooleBundle\Bridge\Log\SimpleAccessLogFormatter` has constants for common formats. Use
them in YAML with `!php/const`:

```yaml
format: !php/const SwooleBundle\SwooleBundle\Bridge\Log\SimpleAccessLogFormatter::FORMAT_COMBINED
```

The constants are the following:

| Constant | Format |
| --- | --- |
| `FORMAT_COMMON` | `%h %l %u %t "%r" %>s %b` |
| `FORMAT_COMMON_TIME` | `%a %l %u %t "%r" %>s %O "%{Referer}i" "%{User-Agent}i" %T %D` |
| `FORMAT_COMMON_VHOST` | `%v %h %l %u %t "%r" %>s %b` |
| `FORMAT_COMBINED` | `%h %l %u %t "%r" %>s %b "%{Referer}i" "%{User-Agent}i"` |
| `FORMAT_REFERER` | `%{Referer}i -> %U` |
| `FORMAT_AGENT` | `%{User-Agent}i` |
| `FORMAT_VHOST` | `%v %l %u %t "%r" %>s %b` |
| `FORMAT_COMMON_DEBIAN` | `%h %l %u %t “%r” %>s %O` |
| `FORMAT_COMBINED_DEBIAN` | `%h %l %u %t “%r” %>s %O “%{Referer}i” “%{User-Agent}i”` |
| `FORMAT_VHOST_COMBINED_DEBIAN` | `%v:%p %h %l %u %t “%r” %>s %O “%{Referer}i” “%{User-Agent}i"` |

The three Debian formats contain typographic quotes, as the Debian configuration they come from does.

## Add Monolog processors to the channel

The access log is an ordinary Monolog channel, so Monolog processors work on it. Tag a processor with the
channel:

```yaml
# config/services.yaml
services:
  Monolog\Processor\MemoryPeakUsageProcessor:
    tags:
      - { name: monolog.processor, channel: 'swoole.access_log' }
```

The processor writes to the record's `extra`, which the bundle's line formatter prints at the end of the line.

## Format directives

The bundle supports a subset of the directives of `mod_log_config`. The code that replaces them is in
[`SimpleAccessLogFormatter`](../src/Bridge/Log/SimpleAccessLogFormatter.php), and the values come from
[`SymfonyAccessLogDataMap`](../src/Bridge/Log/SymfonyAccessLogDataMap.php).

A directive can carry a `<` or `>` after the `%`, as in `%>s`. The bundle accepts the modifier and ignores it.

### Directives without a parameter

| Directive | Writes |
| --- | --- |
| `%%` | A literal `%` |
| `%a` | The client IP address, from Symfony's `Request::getClientIp()`. Trusted proxies apply. |
| `%A` | The `REMOTE_ADDR` server parameter. Apache writes the local address here. |
| `%b` | The size of the response body, or `-` when the body is empty |
| `%B` | The size of the response body, or `0` when the body is empty |
| `%D` | The time taken to serve the request, in microseconds |
| `%f` | `public/index.php` under the current working directory of the worker |
| `%h` | The client IP address, as `%a`. The bundle does no hostname lookup. |
| `%H` | The protocol, from the `SERVER_PROTOCOL` server parameter |
| `%I` | The size of the request, with its request line and headers, or `-` when the request has no body |
| `%m` | The request method |
| `%O` | The size of the response, with its status line and headers, or `-` when the body is empty |
| `%p` | The port from the `Host` header, else the `SERVER_PORT` server parameter. Port `80` on HTTPS is written as `443`. |
| `%q` | The query string with a leading `?`, or nothing when there is no query string |
| `%r` | The request line: method, path, query string and protocol |
| `%s` | The response status code |
| `%S` | The sum of `%I` and `%O`, or `-` when both are empty |
| `%t` | The time the request started, as `[20/Dec/2026:10:04:05 +0000]` |
| `%T` | The time taken to serve the request, in whole seconds |
| `%u` | The `REMOTE_USER` server parameter, or `-` |
| `%U` | The path, without the query string |
| `%v` | The `Host` request header |
| `%V` | The host name of the machine, from `gethostname()` |
| `%k`, `%l`, `%L`, `%P`, `%R`, `%X` | Always `-` |

The sizes count characters, not bytes, when the `mbstring` extension is loaded. A body with multibyte characters
then shows a smaller size than the number of bytes sent.

The time taken to serve the request runs from the start of the request to the moment the bundle writes the log
line. That moment is after the response is sent.

### Directives with a parameter

| Directive | Writes |
| --- | --- |
| `%{NAME}C` | The value of the cookie `NAME`, or `-` |
| `%{NAME}e` | The value of the environment variable `NAME`, or `-` |
| `%{NAME}i` | The value of the request header `NAME`, or `-` |
| `%{NAME}o` | The value of the response header `NAME`, or `-` |
| `%{FORMAT}p` | The port, as `%p`, when `FORMAT` is `canonical` or `local`. Any other `FORMAT` writes `-`. |
| `%{FORMAT}t` | A time. See [time formats](#time-formats). |
| `%{UNIT}T` | The time taken to serve the request: `us` in microseconds, `ms` in milliseconds, any other `UNIT` in seconds |
| `%{NAME}a` | The client IP address, as `%a`. The bundle ignores `NAME`. |
| `%{NAME}n`, `%{NAME}P` | Always `-` |

### Time formats

The `FORMAT` of `%{FORMAT}t` can start with `begin:` or `end:`:

- `begin:`, the default, writes the time the request started.
- `end:` writes the time the bundle writes the log line.

The rest of `FORMAT` is one of the following:

| `FORMAT` | Writes |
| --- | --- |
| `sec` | The Unix time in seconds, in square brackets |
| `msec` | The Unix time in milliseconds, in square brackets |
| `usec` | The Unix time in microseconds, in square brackets |
| Any other text | The time as a date, in square brackets |

The bundle formats a date with `IntlDateFormatter`, in PHP's default time zone, without the fraction of the
second. Write the date as an
[ICU date pattern](https://unicode-org.github.io/icu/userguide/format_parse/datetime/). ICU reads every ASCII
letter as a pattern letter, so put literal text in single quotes:

```
%{dd/MMM/y:HH:mm:ss xx}t          [20/Dec/2026:10:04:05 +0000]
%{end:y-MM-dd'T'HH:mm:ssxxx}t     [2026-12-20T10:04:05+00:00]
```

The bundle also translates `strftime` tokens to ICU, as the following table shows. Most of them do not reach
the translation. The bundle replaces the [directives without a parameter](#directives-without-a-parameter)
first, in the whole format, `%{FORMAT}t` included. A token such as `%b` or `%H` is therefore written as that
directive's value, the body size or the protocol. The last column says which tokens you can use.

| `strftime` token | ICU pattern | Meaning | Usable in `%{FORMAT}t` |
| --- | --- | --- | --- |
| `%a` | `eee` | Abbreviated weekday name | No, read as `%a` |
| `%A` | `eeee` | Full weekday name | No, read as `%A` |
| `%b` | `MMM` | Abbreviated month name | No, read as `%b` |
| `%B` | `MMMM` | Full month name | No, read as `%B` |
| `%C` | `yy` | Two-digit year, not the century | Yes |
| `%d` | `dd` | Day of the month, `01` to `31` | Yes |
| `%D` | `MM/dd/yy` | Month, day and two-digit year | No, read as `%D` |
| `%e` | ` d` | A space, then the day of the month without a leading zero | Yes |
| `%F` | `y-MM-dd` | Year, month and day | Yes |
| `%g` | `yy` | Two-digit year | Yes |
| `%G` | `y` | Year | Yes |
| `%h` | `MMM` | Abbreviated month name | No, read as `%h` |
| `%H` | `HH` | Hour, `00` to `23` | No, read as `%H` |
| `%I` | `KK` | Hour, `00` to `11` | No, read as `%I` |
| `%j` | `D` | Day of the year, without leading zeros | Yes |
| `%k` | ` H` | A space, then the hour, `0` to `23` | No, read as `%k` |
| `%l` | ` h` | A space, then the hour, `1` to `12` | No, read as `%l` |
| `%m` | `MM` | Month, `01` to `12` | No, read as `%m` |
| `%M` | `mm` | Minute | Yes |
| `%p` | `a` | AM or PM marker of the locale | No, read as `%p` |
| `%P` | `a` | AM or PM marker of the locale, not in lowercase | No, read as `%P` |
| `%r` | ` h:mm:ss a` | A space, then the time with an AM or PM marker | No, read as `%r` |
| `%R` | `HH:mm` | Hour and minute | No, read as `%R` |
| `%s` | The Unix time | The Unix time, as digits | No, read as `%s` |
| `%S` | `ss` | Second | No, read as `%S` |
| `%T` | `HH:mm:ss` | Hour, minute and second | No, read as `%T` |
| `%u` | `e` | Day of the week as a number, in the order of the locale | No, read as `%u` |
| `%U` | `ww` | Week of the year | No, read as `%U` |
| `%V` | `ww` | Week of the year | No, read as `%V` |
| `%w` | `c` | Day of the week as a number, in the order of the locale | Yes |
| `%W` | `ww` | Week of the year | Yes |
| `%y` | `yy` | Two-digit year | Yes |
| `%Y` | `y` | Year | Yes |
| `%z` | `xx` | UTC offset, as `+0000` | Yes |
| `%Z` | `z` | Time zone abbreviation | Yes |

The tokens `%c` and `%x` have no ICU equivalent. A format that contains one of them throws a `RuntimeException`
for every request. `%X` is read as the directive `%X` and writes `-`.
