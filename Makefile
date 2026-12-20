# Development commands. Each one runs in the dev container (docker-compose.yml), which has PHP, the Swoole extension and
# everything the tests need, so the host needs only Docker and make. See CONTRIBUTING.md.
#
# Choose the combination on any target: make test PHP=8.5 SWOOLE=swoole
#   PHP:    8.4 (the default, and the version composer.lock is resolved on), 8.5, 8.6 or 8.6-zts
#   SWOOLE: openswoole (the default) or swoole, which does not support PHP 8.6 yet
PHP ?= 8.4
SWOOLE ?= openswoole

# The extension versions CI tests, from the matrix in .circleci/config.yml
OPENSWOOLE_VERSION := v26.11.1
SWOOLE_SRC_VERSION := v6.3.1

ifeq ($(PHP),8.4)
  PHP_TAG := 8.4-cli-alpine3.25
  PHP_API_VERSION := 20240924
  PHP_THREAD_SAFETY := non-zts
else ifeq ($(PHP),8.5)
  PHP_TAG := 8.5-cli-alpine3.25
  PHP_API_VERSION := 20250925
  PHP_THREAD_SAFETY := non-zts
else ifeq ($(PHP),8.6)
  PHP_TAG := 8.6-nts-alpine3.25
  PHP_API_VERSION := 20261112
  PHP_THREAD_SAFETY := non-zts
else ifeq ($(PHP),8.6-zts)
  PHP_TAG := 8.6-zts-alpine3.25
  PHP_API_VERSION := 20261112
  PHP_THREAD_SAFETY := zts
else
  $(error PHP=$(PHP) is not supported: use 8.4, 8.5, 8.6 or 8.6-zts)
endif

ifeq ($(SWOOLE),openswoole)
  SWOOLE_VERSION := $(OPENSWOOLE_VERSION)
else ifeq ($(SWOOLE),swoole)
  SWOOLE_VERSION := $(SWOOLE_SRC_VERSION)
  ifneq ($(filter 8.6%,$(PHP)),)
    $(error Swoole does not support PHP 8.6 yet: use SWOOLE=openswoole)
  endif
else
  $(error SWOOLE=$(SWOOLE) is not supported: use openswoole or swoole)
endif

# What docker-compose.yml builds the dev image from
export PHP_VERSION := $(PHP)
export PHP_TAG PHP_API_VERSION PHP_THREAD_SAFETY SWOOLE_VERSION
export SWOOLE_EXTENSION := $(SWOOLE)

# Extra arguments for the command a target runs, e.g. make feature-tests ARGS="--filter SessionTest"
ARGS ?=

# One container per command, removed when it ends - and with it any server a failed test left running. --no-deps skips
# MySQL, which only the tests need.
RUN := docker compose run --rm --no-deps dev
RUN_WITH_DB := docker compose run --rm dev

.DEFAULT_GOAL := help

.PHONY: help
help: ## List the targets
	@echo "Combination: PHP $(PHP) with $(SWOOLE) $(SWOOLE_VERSION) (change it with PHP= and SWOOLE=)"
	@echo
	@grep -hE '^[a-z/-]+:.*## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*## "}; {printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2}'

.PHONY: build
build: ## Build the dev image for the combination
	docker compose build dev

.PHONY: install
install: ## Install the dependencies for the combination
	$(RUN) docker/dev/composer-install.sh

.PHONY: shell
shell: ## Open a shell in the dev container, with MySQL running
	$(RUN_WITH_DB) bash

.PHONY: test
test: ## Code style, static analysis and unit tests (composer test)
	$(RUN_WITH_DB) composer test

.PHONY: unit-tests
unit-tests: ## Unit tests
	$(RUN_WITH_DB) composer unit-tests -- $(ARGS)

.PHONY: feature-tests
feature-tests: ## Feature tests, which start real servers; PARATEST_PROCESSES sets how many run at once
	$(RUN_WITH_DB) composer feature-tests -- $(ARGS)

.PHONY: analyse
analyse: ## PHPStan on src and tests, and the code style check
	$(RUN) composer analyse

.PHONY: phpcs
phpcs: ## PHP_CodeSniffer
	$(RUN) composer phpcs

.PHONY: cs-fix
cs-fix: ## Fix the code style (php-cs-fixer, then phpcbf)
	$(RUN) sh -c 'composer cs-fix; composer phpcbf; true'

.PHONY: grumphp
grumphp: ## Every check CI runs on a pull request, the feature tests included
	$(RUN_WITH_DB) composer grumphp_complete

.PHONY: console
console: ## Run the test application's console, e.g. make console ARGS="debug:config swoole"
	$(RUN) composer console -- $(ARGS)

.PHONY: serve
serve: ## Run the test application's server on http://localhost:9501
	docker compose run --rm -p 9501:9501 dev composer console -- swoole:server:run --host 0.0.0.0 --port 9501

# The documentation site is built with VitePress, in a Node container of its own. Files it writes belong to you.
DOCS_RUN := docker run --rm --init -u $(shell id -u):$(shell id -g) -e HOME=/tmp -v $(CURDIR)/docs:/docs -w /docs

.PHONY: docs
docs: ## Serve the documentation site on http://localhost:5173/swoole-bundle/, reloading as you edit docs/
	$(DOCS_RUN) -p 5173:5173 node:24-alpine sh -c 'npm ci --no-audit --no-fund && npm run dev -- --port 5173'

.PHONY: docs-build
docs-build: ## Build the documentation site into docs/.vitepress/dist; fails on a link to a page that does not exist
	$(DOCS_RUN) node:24-alpine sh -c 'npm ci --no-audit --no-fund && npm run build'

.PHONY: down
down: ## Stop MySQL and remove the containers
	docker compose down --remove-orphans

.PHONY: clean/coverage
clean/coverage:
	@rm -rf cov/*
	@rm -rf clover.xml

.PHONY: clean/tests/resources
clean/tests/resources:
	@rm -rf tests/Fixtures/resources/*.pid
	@rm -rf tests/Fixtures/resources/*.txt

.PHONY: clean/fixtures/cache
clean/fixtures/cache:
	@rm -rf tests/Fixtures/Symfony/app/var/cache/*
	@rm -rf tests/Fixtures/Symfony/app/var-*/cache/*

.PHONY: clean/fixtures/logs
clean/fixtures/logs:
	@rm -rf tests/Fixtures/Symfony/app/var/log/*
	@rm -rf tests/Fixtures/Symfony/app/var-*/log/*

# the per-worker var directories and controllers parallel feature tests render
.PHONY: clean/fixtures/workers
clean/fixtures/workers:
	@rm -rf tests/Fixtures/Symfony/app/var-*
	@rm -f tests/Fixtures/Symfony/TestBundle/Controller/ReplacedContent/ReplacedContentTestController[0-9]*.php

.PHONY: clean
clean: clean/coverage clean/fixtures/cache clean/fixtures/logs clean/fixtures/workers clean/tests/resources ## Remove coverage, the test application's caches and logs, and what a test run leaves behind
