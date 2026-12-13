# Swoole Server Blackfire integration

Blackfire (https://blackfire.io/docs/) is a profiler for PHP applications.

By default, blackfire does not work with Swoole Server, however, the bundle can instrument the Swoole server to produce data for blackfire. The profiler comes from the work of [https://github.com/upscalesoftware/swoole-blackfire](https://github.com/upscalesoftware/swoole-blackfire) and [https://github.com/upscalesoftware/swoole-reflection](https://github.com/upscalesoftware/swoole-reflection), which the bundle now carries itself, so that it follows the Swoole and OpenSwoole versions the bundle supports and needs no other library.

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
