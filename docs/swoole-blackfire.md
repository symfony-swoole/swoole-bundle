# Profile and monitor requests with Blackfire and Tideways

A worker of the server serves many requests in one long-running PHP process. The bundle starts and stops a
profile or a trace around each request, so that [Blackfire](https://blackfire.io/docs/) and
[Tideways](https://tideways.com/) see one request at a time. Three settings turn this on:

| Setting | What it does |
| --- | --- |
| `swoole.http_server.services.blackfire_profiler` | Profiles a request when the request asks for a profile |
| `swoole.http_server.services.blackfire_monitoring` | Sends every request to Blackfire monitoring as a transaction |
| `swoole.http_server.services.tideways_apm.enabled` | Sends every request to Tideways |

All three are off by default.

> [!NOTE]
> The bundle adds these to the server of `swoole:server:run`, `swoole:server:start` and `swoole:server:restart`.
> The server of `swoole:server:profile` does not get them.

## Profile a request with Blackfire

The profiler needs the Blackfire PHP extension and the Blackfire agent. It does not need the Blackfire PHP SDK.

1. Install the agent and the PHP extension. Follow
   [Blackfire's installation guide](https://blackfire.io/docs/up-and-running/installation).
2. Turn on the profiler:

    ```yaml
    # config/packages/swoole.yaml
    swoole:
      http_server:
        services:
          blackfire_profiler: true
    ```

3. Restart the server.
4. Profile a request with the Blackfire CLI or the Blackfire browser extension:

    ```bash
    blackfire curl http://localhost:9501/
    ```

The bundle profiles each request that carries Blackfire's `X-Blackfire-Query` header. The CLI and the browser
extension send that header. The bundle stops the profile right before the response sends its headers, and adds
the `X-Blackfire-Response` header, which the client reads its result from.

If the probe cannot start, the response carries an `X-Blackfire-Error` header instead, and the Blackfire client
shows the error. The probe cannot start when the query is not valid, or when another profile runs in the same
worker.

Without the extension, the bundle serves a request that asks for a profile like any other request.

### Choose which requests are profiled

The default profiler, `BlackfireProfiler`, profiles the requests that carry the `X-Blackfire-Query` header. To
decide differently, implement `SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler`. For example, you
can profile several requests as one profile, or start a profile on a condition of your own.

```php
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profile;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler;
use Swoole\Http\Request;

final class MyProfiler implements Profiler
{
    public function start(Request $request): ?Profile
    {
        // Return null to leave this request unprofiled.
        // Otherwise, start profiling and return the profile. The bundle calls its stop() once:
        // right before the response sends its headers, or after the request if the response sent nothing.
    }
}
```

Register your class as the `Profiler` service:

```yaml
# config/services.yaml
services:
  SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler:
    class: App\Profiling\MyProfiler
```

## Monitor requests with Blackfire

Monitoring needs the Blackfire PHP SDK in your application, and the Blackfire extension in the server.

> [!WARNING]
> The bundle checks for the `blackfire/php-sdk` package when it compiles the container. If the package is
> missing at that moment, `blackfire_monitoring: true` does nothing, and the bundle reports no error.

1. Install the agent and the PHP extension, and set up monitoring. Follow
   [Blackfire's documentation](https://blackfire.io/docs/).
2. Install the SDK:

    ```bash
    composer require blackfire/php-sdk
    ```

3. Turn on monitoring:

    ```yaml
    # config/packages/swoole.yaml
    swoole:
      http_server:
        services:
          blackfire_monitoring: true
    ```

4. Clear the cache and restart the server.

The bundle starts a Blackfire transaction for each request and stops it after the response. It names the
transaction after the method and the path, for example `GET /products`. It also sets the attributes
`http.target`, `http.url`, `http.method`, `http.host`, `host` and `framework`.

## Monitor requests with Tideways

Tideways needs the Tideways PHP extension, which provides the class `Tideways\Profiler`.

> [!WARNING]
> The bundle checks for `Tideways\Profiler` when it compiles the container. If you compile the container in a
> process without the extension, such as a build step, `tideways_apm.enabled: true` does nothing, and the bundle
> reports no error.

1. Install the Tideways daemon and the PHP extension. Follow
   [Tideways' documentation](https://tideways.com/).
2. Turn on Tideways. The service name is optional, and defaults to `web`:

    ```yaml
    # config/packages/swoole.yaml
    swoole:
      http_server:
        services:
          tideways_apm:
            enabled: true
            service_name: 'app_name'
    ```

3. Clear the cache and restart the server.

For each request, the bundle does the following:

- It starts a Tideways trace with the service name. An empty `service_name` becomes `web`.
- It marks the trace as a web transaction, and sets the custom variables `http.host`, `http.method` and
  `http.url`. The value of `http.url` is the path, without the query string.
- It reports an exception that leaves the request to Tideways, and then throws it again.
- It stops the trace after the response.

To start a developer session, send one of the following with the request. The bundle passes it to Tideways:

- The query parameter `_tideways`
- The header `X-TIDEWAYS-PROFILER`
- The cookie `TIDEWAYS_SESSION`

To tag a trace with a reference id, send the query parameter `_tideways_ref`, the header `X-Tideways-Ref`, or the
cookie `TIDEWAYS_REF`. The bundle sets it as the custom variable `tw.ref`.
