#!/bin/sh
# Installs the dependencies in the dev container (`make install`).
#
# composer.lock is resolved on PHP 8.4, and lisachenko/z-engine has a branch per PHP version: the 8.4 one the lock
# pins does not install on another PHP version. There, this re-resolves z-engine for the running PHP and then puts
# composer.lock back the way it was, so the lock in the checkout stays the one to commit. vendor/ then holds what this
# PHP version needs, and the next `make install` on 8.4 goes back to what the lock says.
set -eu

if php -r 'exit(PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80500 ? 0 : 1);'; then
    exec composer install --no-interaction "$@"
fi

saved_lock="$(mktemp)"
cp composer.lock "$saved_lock"
trap 'cp "$saved_lock" composer.lock && rm -f "$saved_lock"' EXIT

echo "composer.lock is resolved on PHP 8.4: re-resolving z-engine for PHP $(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;'), then restoring composer.lock"
composer update lisachenko/z-engine --with-dependencies --no-interaction "$@"
