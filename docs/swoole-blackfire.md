# Swoole Server Blackfire integration

Blackfire (https://blackfire.io/docs/) is a profiler for PHP applications.

By default, blackfire does not work with Swoole Server, however, the bundle can instrument the Swoole server to produce data for blackfire. The profiler comes from the work of [https://github.com/upscalesoftware/swoole-blackfire](https://github.com/upscalesoftware/swoole-blackfire), which the bundle now carries itself, so that it can follow the Blackfire SDK's new major versions.

## How to use?

First of all, setup blackfire following their docs [https://blackfire.io/docs/up-and-running/installation](https://blackfire.io/docs/up-and-running/installation)
 
Then, install the Blackfire SDK and the swoole-reflection library the profiler uses

```shell script
composer require blackfire/php-sdk upscale/swoole-reflection
```

That's it! The bundle will automatically detect that both libraries were installed and it will instrument the server.

If, for some reason, you want to explicitly disable the profiler, you can do so from the bundle configuration, see [here](configuration-reference.md)