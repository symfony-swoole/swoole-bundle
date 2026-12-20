# Contributing guide

Thank you for wanting to improve swoole-bundle. This guide takes you from a fresh clone to a pull request.

To find your way around the code first, [the architecture overview](docs/architecture.md) explains what runs where
and how a request gets from Swoole to the kernel.

- [Getting started](#getting-started)
  - [With Docker and make](#with-docker-and-make)
  - [In a devcontainer or GitHub Codespaces](#in-a-devcontainer-or-github-codespaces)
  - [Choosing the PHP version and extension](#choosing-the-php-version-and-extension)
  - [Without Docker](#without-docker)
- [What the checks are](#what-the-checks-are)
  - [Unit tests](#unit-tests)
  - [Feature tests](#feature-tests)
  - [Static analysis and code style](#static-analysis-and-code-style)
  - [Code coverage](#code-coverage)
- [Trying a change in the test application](#trying-a-change-in-the-test-application)
- [Creating a pull request](#creating-a-pull-request)

## Getting started

### With Docker and make

You need Git, Docker with Compose v2 and make. Nothing else is installed on your machine: PHP, the Swoole extension
and MySQL run in containers.

```sh
git clone https://github.com/symfony-swoole/swoole-bundle.git
cd swoole-bundle
make install
make test
```

`make install` builds the dev image the first time, which compiles the Swoole extension and takes a few minutes. On
x86-64 the build can reuse the layers CI publishes, and is quicker. `make test` runs the code style check, PHPStan and
the unit tests. `make` alone lists every target:

| Target               | What it does                                                                   |
|----------------------|--------------------------------------------------------------------------------|
| `make install`       | Installs the dependencies                                                      |
| `make test`          | Code style, static analysis and unit tests                                     |
| `make unit-tests`    | Unit tests                                                                     |
| `make feature-tests` | Feature tests, which start real servers                                        |
| `make analyse`       | PHPStan on `src` and `tests`, and the code style check                         |
| `make phpcs`         | PHP_CodeSniffer                                                                |
| `make cs-fix`        | Fixes the code style                                                           |
| `make grumphp`       | Every check CI runs on a pull request, the feature tests included              |
| `make shell`         | A shell in the dev container, with MySQL running                               |
| `make console`       | The test application's console, e.g. `make console ARGS="debug:config swoole"` |
| `make serve`         | The test application's server on <http://localhost:9501>                       |
| `make down`          | Stops MySQL and removes the containers                                         |
| `make clean`         | Removes coverage, the test application's caches and logs, and test leftovers  |

`ARGS` passes arguments on to the command, e.g. `make unit-tests ARGS="--filter ServerTest"`.

Every command runs in a container of its own, which is removed when the command ends, and with it any server a
failed test left running. Your checkout is mounted into it, so edit with whatever you like on your machine. `vendor/`
is in the checkout too, for your IDE.

The container runs as user 1000. On Linux, if your own user has another id, the files the container creates
(`vendor/`, caches) belong to user 1000; the devcontainer below maps the user for you.

### In a devcontainer or GitHub Codespaces

The repository has a [devcontainer](.devcontainer/devcontainer.json) built on the same compose service. Open the
repository in VS Code with the Dev Containers extension, in PhpStorm, or in a GitHub Codespace, and it starts the
dev container and MySQL and installs the dependencies. Inside it, run the composer scripts directly: `composer test`,
`composer feature-tests` and the others under [What the checks are](#what-the-checks-are).

### Choosing the PHP version and extension

The bundle supports PHP 8.4, 8.5 and 8.6 with either OpenSwoole or Swoole, and CI tests every combination. `make`
works on PHP 8.4 with OpenSwoole unless told otherwise:

```sh
make install test PHP=8.5 SWOOLE=swoole
```

`PHP` is `8.4`, `8.5`, `8.6` or `8.6-zts`; `SWOOLE` is `openswoole` or `swoole`, which does not support PHP 8.6 yet.
Each combination has an image of its own. Run `make install` again after switching, since some dependencies differ
between PHP versions.

`composer.lock` is resolved on PHP 8.4. On another version `make install` re-resolves the one package that differs,
`lisachenko/z-engine`, and then restores `composer.lock`, so the lock you commit is always the 8.4 one. If you change
the dependencies, do it on PHP 8.4.

### Without Docker

You need PHP 8.4 or later with OpenSwoole 26.11.1 or Swoole 6.3.1 and the `ffi`, `intl`, `pcntl`, `sockets`, `apcu`,
`inotify` and `pdo_mysql` extensions, Composer, and a MySQL 8 server for the tests: set `DATABASE_HOST` to it, with
user `user`, password `pass`, database `db` and the grant described under [Feature tests](#feature-tests). The
[Dockerfile](Dockerfile) shows how each extension is built. Then:

```sh
composer install
composer test
```

## What the checks are

`make` runs these composer scripts in the dev container. In the devcontainer, or without Docker, run them directly.

### Unit tests

`composer unit-tests` (`make unit-tests`) runs `tests/Unit`. `composer test` (`make test`) runs them after the code
style check and PHPStan.

### Feature tests

`composer feature-tests` (`make feature-tests`) runs `tests/Feature`, which starts real servers, commands and task
workers on the test application in `tests/Fixtures/Symfony`. A change in behaviour needs one, and they have to pass
before a pull request is merged.

They run in parallel through [ParaTest](https://github.com/paratestphp/paratest), four workers by default - set
`PARATEST_PROCESSES` to change that, e.g. `make feature-tests PARATEST_PROCESSES=8`. Each worker gets a slice of the
shared resources of its own, so they do not trip over each other: a block of eight ports starting at 9999, its own
`var-<worker>` directory for caches, logs and the pid file, and its own `db_<worker>` database. To debug a test the
one-at-a-time way, `composer feature-tests-serial` runs the same suite on port 9999 and the `db` database.

The worker databases are created on demand by the test user itself, which needs the grant that `docker/mysql/init`
installs - it covers `db_1`, `db_2` and every other worker database in one statement. The compose stack applies it when
MySQL first initialises and CI applies it after starting its container, so normally there is nothing to do. A MySQL
data directory that already existed will not pick it up, though; apply it once by hand in that case:

```sh
docker compose exec db mysql -uroot -proot -e "GRANT ALL ON \`db\_%\`.* TO 'user'@'%'"
```

Without Docker, a failed run may leave servers running. To find and stop them:

```sh
lsof -i :9999-10063 | grep php
kill -9 $(lsof -t -i :9999-10063)
```

### Static analysis and code style

- `composer analyse` (`make analyse`): PHPStan on `src` (`phpstan.neon`) and on `tests` (`phpstan.tests.neon`), and
  the php-cs-fixer check.
- `composer phpcs` (`make phpcs`): PHP_CodeSniffer with the rules in `phpcs.xml`.
- `composer cs-fix` and `composer phpcbf` (`make cs-fix`): fix what the two style checkers can.
- `composer grumphp_complete` (`make grumphp`): all of the above, the unit tests and the feature tests, as CI runs them.

### Code coverage

Gathering coverage needs `xdebug` or `pcov`, and Swoole does not officially support either, so the suite uses some
tricks to gather it reliably, especially for the feature tests. CI gathers it in images of its own: the
`coverage-pcov`, `coverage-xdebug`, `coverage-xdebug-feature-with-retry` and `merge-code-coverage` services in
[docker-compose.yml](docker-compose.yml), run by the coverage jobs in [.circleci/config.yml](.circleci/config.yml).

Both coverage paths run in parallel, four workers by default (`PARATEST_PROCESSES`): `composer
feature-code-coverage` hands the suite to ParaTest, and `tests/run-feature-tests-code-coverage.sh` - the xdebug path,
which retries individual files because xdebug makes the servers slow enough to time out occasionally - deals the files
out to that many shards instead. Each shard exports a `TEST_TOKEN`, which is what keeps it off the other shards'
ports, var directories and databases. Set `PARATEST_PROCESSES=1` for the old one-at-a-time behaviour, or run
`composer feature-code-coverage-serial`.

Coverage arrives from two places and both end up in `cov/`: PHPUnit measures the test process, while the
`CoverageBundle` measures the Swoole server processes from the inside and writes a `.cov` file per server, manager
and console command. Those file names have to stay unique - they are what `phpcov merge` reads, and `composer
merge-code-coverage` merges them into `clover.xml`.

## Trying a change in the test application

`tests/Fixtures/Symfony` is a Symfony application with the bundle installed, which the feature tests run in many
configurations. `make serve` starts its server on <http://localhost:9501>, and `make console` runs its console. To see
the bundle in an application of your own, the [demo](https://github.com/symfony-swoole/swoole-bundle-symfony-demo)
runs on every supported PHP version and extension.

## Changing the documentation

The pages in `docs/` are the [documentation site](https://symfony-swoole.github.io/swoole-bundle/), built with
[VitePress](https://vitepress.dev/) and published from `develop` on every push. `make docs` serves it on
<http://localhost:5173/swoole-bundle/> and reloads as you edit, and `make docs-build` builds it the way CI does,
failing on a link to a page that doesn't exist. Both run in a Node container; nothing needs installing.

Write links between pages as relative links to the `.md` files, so they work on GitHub too. A link that leaves `docs/`,
such as `../src/Server/HttpServer.php`, goes to the file on GitHub on the site. A new page needs an entry in the
sidebar, in `docs/.vitepress/config.mts`.

## Creating a pull request

1. [Fork this repository](https://docs.github.com/en/pull-requests/collaborating-with-pull-requests/working-with-forks/fork-a-repo)
   and create a branch from `develop`. Pull requests go to `develop`; `master` follows the releases.
2. Make your change, with unit or feature tests that fail without it.
3. Run `make test`, and `make feature-tests` if your change touches anything a server runs. `make cs-fix` fixes most
   style findings.
4. Push the branch and open a pull request against `develop`.
5. Give the pull request a [Conventional Commits](https://www.conventionalcommits.org/) title, such as
   `fix(coroutines): ...` or `feat: ...`. Pull requests are squash-merged, so the title becomes the commit on `develop`
   and the line in the changelog.
6. CI runs every PHP version, extension and Symfony version, with the locked, lowest and latest dependencies. If a job
   fails, push a fix to the same branch.

Not sure where to start? Issues labelled
[good first issue](https://github.com/symfony-swoole/swoole-bundle/labels/good%20first%20issue) are small and
self-contained, and [Discussions](https://github.com/symfony-swoole/swoole-bundle/discussions) is the place for
questions.
