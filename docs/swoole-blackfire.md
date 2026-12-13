# Swoole Server Blackfire integration

Blackfire (https://blackfire.io/docs/) is a profiler for PHP applications.

By default, blackfire does not work with Swoole Server, however, the bundle can instrument the Swoole server to produce data for blackfire. It needs no library for that, only the Blackfire PHP extension.

## How to use?

First of all, setup blackfire following their docs [https://blackfire.io/docs/up-and-running/installation](https://blackfire.io/docs/up-and-running/installation)
 
Then switch the profiler on in the bundle configuration, see [here](configuration-reference.md):

```yaml
swoole:
  http_server:
    services:
      blackfire_profiler: true
```

The bundle then instruments the server, and every request that carries Blackfire's `X-Blackfire-Query` header (sent by the Blackfire CLI and browser extension) is profiled. The Blackfire SDK is not needed for this, only the Blackfire PHP extension; without the extension, requests are served as if they had not asked for a profile.

## Deciding what to profile

`BlackfireProfiler` profiles the requests that ask for it with the `X-Blackfire-Query` header. To decide differently - profile a run of requests as one profile, or start a profile on a condition of your own - implement `SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler` and register your class as that service:

```php
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profile;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler;
use Swoole\Http\Request;

final class MyProfiler implements Profiler
{
    public function start(Request $request): ?Profile
    {
        // null: this request is not profiled. Otherwise start profiling and return the profile:
        // its stop() is called once, right before the response sends its headers.
    }
}
```

```yaml
services:
  SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler:
    class: App\Profiling\MyProfiler
```
