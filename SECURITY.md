# Security policy

## Supported versions

swoole-bundle is released from `develop`, and fixes go into the next release. Only the latest release gets security
fixes: before 1.0, that is the newest `0.x` minor version, at the moment 0.37. Upgrade to it to get a fix.

## Reporting a vulnerability

Please do not open a public issue, pull request or discussion for a vulnerability.

Report it privately through GitHub instead: on the repository's
[Security tab](https://github.com/symfony-swoole/swoole-bundle/security), choose **Report a vulnerability**. The report
is visible only to you and the maintainers.

Please include:

- what an attacker can do, and under which configuration (for example: with coroutines on, with the API server
  enabled, with a particular session storage);
- the bundle, extension (Swoole or OpenSwoole) and PHP versions you found it on;
- steps or code that reproduce it.

You will get an answer within a week. Once a fix is released, we publish a GitHub security advisory and credit you,
unless you would rather not be named.

## What is in scope

The bundle's own code in this repository. Vulnerabilities in Swoole, OpenSwoole, PHP or Symfony belong to those
projects; if the bundle makes one of them reachable or worse, report that here too.

Coroutines are an alpha feature and not ready for production (see the README): race conditions between coroutines
sharing a service the bundle does not know to be stateful are a known limitation, not a vulnerability in itself.
