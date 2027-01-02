---
layout: home

hero:
  name: Swoole Bundle
  text: Symfony on Swoole and OpenSwoole
  tagline: Your application boots once and serves every request from memory, from an HTTP server started by a console command.
  actions:
    - theme: brand
      text: Get started
      link: /getting-started
    - theme: alt
      text: Configuration
      link: /configuration-reference
    - theme: alt
      text: Try the demo
      link: /demo

features:
  - title: A long-running HTTP server
    details: Workers keep the booted kernel between requests. Static files are served with the MIME types you configure, and the API server reloads workers, shuts the server down and reports metrics.
    link: /getting-started
    linkText: Quick start
  - title: Coroutines (alpha)
    details: A worker handles many requests at once, and services that hold request state get an instance per coroutine. Not ready for production yet. A solution to the race conditions it leaves is being developed.
    link: /coroutines
    linkText: How coroutines work
  - title: Messenger on task workers
    details: Send Messenger messages to the server's own task workers, with no message broker in between.
    link: /swoole-task-symfony-messenger-transport
  - title: Commands in task workers (experimental)
    details: Run messenger:consume and other long-running commands inside the server, which supervises them and keeps answering health checks.
    link: /swoole-task-worker-commands
  - title: Hot module reload (alpha)
    details: Workers reload when your code changes, and swoole:server:watch restarts the server for changes a reload can't apply.
    link: /hot-module-reload
  - title: WebSocket server
    details: WebSocket connections on a port of their own, a handler per path. The handshake goes through your kernel, so your firewalls decide who connects.
    link: /websocket
  - title: Liveness endpoint
    details: Answers on a port of its own from a dedicated process, so it keeps answering while every worker is busy. Add your own checks.
    link: /swoole-health
  - title: Logs that say who wrote them
    details: Access logs in the format of Apache's mod_log, and the worker, coroutine and command on every log record.
    link: /swoole-logging-context
  - title: Debugging and profiling
    details: Xdebug sessions per request, per worker start or per task, Blackfire profiles of the requests that ask for one, and Blackfire or Tideways monitoring.
    link: /swoole-xdebug
  - title: Swoole or OpenSwoole
    details: Either extension, on PHP 8.4 to 8.6, with Symfony 7.4 or 8.1 and later.
    link: /getting-started#requirements
    linkText: Requirements
---
