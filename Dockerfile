ARG PHP_TAG="8.4-cli-alpine3.25"
ARG COMPOSER_TAG="2.9.5"
ARG PIE_TAG="1.6.4-bin"

# PIE, the PHP Installer for Extensions, which builds the extensions that are not bundled with PHP: the php:8.6 images
# no longer ship pecl. Mounted into the steps that use it, so it is in no image.
FROM ghcr.io/php/pie:${PIE_TAG} AS pie

FROM php:$PHP_TAG AS ext-builder
# unzip: PIE extracts the extensions' sources with it
RUN apk add --no-cache linux-headers unzip
RUN docker-php-source extract && \
    apk add --no-cache --virtual .phpize-deps $PHPIZE_DEPS

FROM ext-builder AS ext-inotify
RUN --mount=type=bind,from=pie,source=/pie,target=/usr/local/bin/pie \
    pie install --no-cache arnaud-lb/inotify

FROM ext-builder AS ext-pcntl
RUN docker-php-ext-install pcntl

# Required by donatj/mock-webserver, which the feature tests point the http client at: it finds a free
# port and waits for its server to answer through socket_create()/socket_bind() rather than through
# streams. Test-only, but installed here because the extension has to be in every image that runs the
# suite.
FROM ext-builder AS ext-sockets
RUN docker-php-ext-install sockets

FROM ext-builder AS ext-intl
RUN apk add --no-cache icu-dev && \
    docker-php-ext-install intl

# PHPUnit needs mbstring, which the php images no longer compile in from PHP 8.6 on. It is built where it is missing,
# into /ext and /conf.d, which stay empty where PHP has it already.
FROM ext-builder AS ext-mbstring
RUN mkdir -p /ext /conf.d && \
    if ! php -m | grep -qx mbstring; then \
        apk add --no-cache oniguruma-dev && \
        docker-php-ext-install mbstring && \
        cp "$(php -r 'echo ini_get("extension_dir");')/mbstring.so" /ext/ && \
        cp /usr/local/etc/php/conf.d/docker-php-ext-mbstring.ini /conf.d/; \
    fi

FROM ext-builder AS ext-apcu
# APCu's latest release, 5.1.28, does not build on PHP 8.6, and its master does: PHP 8.6 builds master as of this
# commit until APCu releases again.
ARG APCU_PHP86_COMMIT="5f76aa6322da038885e4eeb2b59f9708a4266206"
RUN --mount=type=bind,from=pie,source=/pie,target=/usr/local/bin/pie \
    if [ "$(php -r 'echo PHP_VERSION_ID >= 80600 ? 1 : 0;')" = "1" ]; then \
        pie install --no-cache "apcu/apcu:dev-master#${APCU_PHP86_COMMIT}"; \
    else \
        pie install --no-cache apcu/apcu; \
    fi && \
    echo "apc.enabled=1" >> /usr/local/etc/php/conf.d/docker-php-ext-apcu.ini && \
    echo "apc.enable_cli=1" >> /usr/local/etc/php/conf.d/docker-php-ext-apcu.ini

FROM ext-builder AS ext-mysql
RUN docker-php-ext-install pdo_mysql && \
    docker-php-ext-install pdo_mysql

FROM ext-builder AS ext-ffi
RUN apk add --no-cache libffi-dev unzip \
    && docker-php-ext-configure ffi --with-ffi \
    && docker-php-ext-install ffi

FROM ext-builder AS ext-xdebug
ARG XDEBUG_TAG="3.5.0"
RUN --mount=type=bind,from=pie,source=/pie,target=/usr/local/bin/pie \
    pie install --no-cache "xdebug/xdebug:$XDEBUG_TAG"

FROM ext-builder AS ext-swoole
RUN apk add --no-cache git openssl-dev liburing liburing-dev
ARG SWOOLE_EXTENSION="openswoole"
ARG SWOOLE_VERSION="26.11.1"
RUN if $(echo "${SWOOLE_VERSION}" | grep -qE '^[4-9]\.[0-9]+\.[0-9]+$'); then SWOOLE_GIT_REF="v${SWOOLE_VERSION}"; else SWOOLE_GIT_REF="${SWOOLE_VERSION}"; fi && \
    if [ "$SWOOLE_EXTENSION" == "openswoole" ]; then SWOOLE_GIT_REPOSITORY="openswoole/ext-openswoole"; else SWOOLE_GIT_REPOSITORY="swoole/swoole-src"; fi && \
    if [ "$SWOOLE_EXTENSION" == "openswoole" ]; then SWOOLE_ENABLE_IO_URING="--enable-io-uring"; else SWOOLE_ENABLE_IO_URING="--enable-iouring --enable-uring-socket"; fi && \
    git clone "https://github.com/${SWOOLE_GIT_REPOSITORY}.git" --branch "${SWOOLE_GIT_REF}" --depth 1 src && \
    cd src && \
    phpize && \
    ./configure ${SWOOLE_ENABLE_IO_URING} && \
    make && \
    make install && \
    docker-php-ext-enable "${SWOOLE_EXTENSION}"

FROM ext-builder AS ext-pcov
RUN --mount=type=bind,from=pie,source=/pie,target=/usr/local/bin/pie \
    pie install --no-cache pecl/pcov
RUN echo "pcov.enabled=1" >> /usr/local/etc/php/conf.d/docker-php-ext-pcov.ini && \
    echo "pcov.directory=/usr/src/app/src" >> /usr/local/etc/php/conf.d/docker-php-ext-pcov.ini

FROM php:$PHP_TAG AS base
WORKDIR /usr/src/app
RUN addgroup -g 1000 -S runner && \
    adduser -u 1000 -S app -G runner && \
    chown app:runner /usr/src/app
# The account the user_group feature test configures its workers to run as. Swoole 6.3 refuses a server
# whose user or group does not exist as soon as it is configured, even when it never switches to them.
RUN addgroup -S group_test && \
    adduser -S -D -H -G group_test user_test
RUN apk add --no-cache vim libstdc++ icu lsof libffi liburing oniguruma
# php -i | grep 'PHP API' | sed -e 's/PHP API => //'
ARG PHP_API_VERSION="20240924"
# "zts" on a thread-safe PHP (the php:*-zts images), whose extensions live in no-debug-zts-<API> instead
ARG PHP_THREAD_SAFETY="non-zts"
ARG SWOOLE_EXTENSION="openswoole"
COPY --from=ext-swoole /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/${SWOOLE_EXTENSION}.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/${SWOOLE_EXTENSION}.so
COPY --from=ext-swoole /usr/local/etc/php/conf.d/docker-php-ext-${SWOOLE_EXTENSION}.ini /usr/local/etc/php/conf.d/docker-php-ext-${SWOOLE_EXTENSION}.ini
COPY --from=ext-inotify /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/inotify.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/inotify.so
COPY --from=ext-inotify /usr/local/etc/php/conf.d/docker-php-ext-inotify.ini /usr/local/etc/php/conf.d/docker-php-ext-inotify.ini
COPY --from=ext-pcntl /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/pcntl.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/pcntl.so
COPY --from=ext-pcntl /usr/local/etc/php/conf.d/docker-php-ext-pcntl.ini /usr/local/etc/php/conf.d/docker-php-ext-pcntl.ini
COPY --from=ext-sockets /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/sockets.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/sockets.so
COPY --from=ext-sockets /usr/local/etc/php/conf.d/docker-php-ext-sockets.ini /usr/local/etc/php/conf.d/docker-php-ext-sockets.ini
COPY --from=ext-intl /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/intl.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/intl.so
COPY --from=ext-intl /usr/local/etc/php/conf.d/docker-php-ext-intl.ini /usr/local/etc/php/conf.d/docker-php-ext-intl.ini
COPY --from=ext-apcu /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/apcu.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/apcu.so
COPY --from=ext-apcu /usr/local/etc/php/conf.d/docker-php-ext-apcu.ini /usr/local/etc/php/conf.d/docker-php-ext-apcu.ini
COPY --from=ext-mysql /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/pdo_mysql.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/pdo_mysql.so
COPY --from=ext-mysql /usr/local/etc/php/conf.d/docker-php-ext-pdo_mysql.ini /usr/local/etc/php/conf.d/docker-php-ext-pdo_mysql.ini
COPY --from=ext-ffi /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/ffi.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/ffi.so
COPY --from=ext-ffi /usr/local/etc/php/conf.d/docker-php-ext-ffi.ini /usr/local/etc/php/conf.d/docker-php-ext-ffi.ini
COPY --from=ext-mbstring /ext/ /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/
COPY --from=ext-mbstring /conf.d/ /usr/local/etc/php/conf.d/

FROM composer:${COMPOSER_TAG} AS composer-bin
FROM base AS composer
ENV COMPOSER_ALLOW_SUPERUSER="1"
COPY --chown=app:runner --from=composer-bin /usr/bin/composer /usr/local/bin/composer

FROM composer AS ci
RUN apk add --no-cache git gpg gpg-agent gpgv

# The development environment, which `make` and the devcontainer work in (see CONTRIBUTING.md): the ci image, with the
# checkout mounted over /usr/src/app. Git is told the mounted checkout is safe, since its owner on the host is rarely
# the app user, and the app user owns the directory the composer cache volume is mounted on.
FROM ci AS dev
RUN apk add --no-cache bash && \
    git config --system --add safe.directory /usr/src/app && \
    mkdir -p /home/app/.cache/composer && \
    chown -R app:runner /home/app
ENV COMPOSER_CACHE_DIR="/home/app/.cache/composer"
USER app:runner

FROM composer AS base-coverage-xdebug
RUN apk add --no-cache git bash
ARG PHP_API_VERSION="20240924"
ARG PHP_THREAD_SAFETY="non-zts"
COPY --from=ext-xdebug /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/xdebug.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/xdebug.so
COPY --from=ext-xdebug /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini
RUN if [ -f /usr/local/etc/php/conf.d/docker-php-ext-swoole.ini ]; then \
        echo "swoole.enable_fiber_mock=On" >> /usr/local/etc/php/conf.d/docker-php-ext-swoole.ini; \
    fi
RUN if [ -f /usr/local/etc/php/conf.d/docker-php-ext-openswoole.ini ]; then \
        echo "openswoole.use_fiber_context=On" >> /usr/local/etc/php/conf.d/docker-php-ext-openswoole.ini; \
    fi
USER app:runner
ENV COVERAGE="1" \
    COMPOSER_ALLOW_SUPERUSER="1" \
    XDEBUG_MODE="coverage"

FROM composer AS base-coverage-pcov
RUN apk add --no-cache git
ARG PHP_API_VERSION="20240924"
ARG PHP_THREAD_SAFETY="non-zts"
COPY --from=ext-pcov /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/pcov.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/pcov.so
COPY --from=ext-pcov /usr/local/etc/php/conf.d/docker-php-ext-pcov.ini /usr/local/etc/php/conf.d/docker-php-ext-pcov.ini
RUN if [ -f /usr/local/etc/php/conf.d/docker-php-ext-swoole.ini ]; then \
        echo "swoole.enable_fiber_mock=On" >> /usr/local/etc/php/conf.d/docker-php-ext-swoole.ini; \
    fi
RUN if [ -f /usr/local/etc/php/conf.d/docker-php-ext-openswoole.ini ]; then \
        echo "openswoole.use_fiber_context=On" >> /usr/local/etc/php/conf.d/docker-php-ext-openswoole.ini; \
    fi
USER app:runner
ENV COVERAGE="1" \
    COMPOSER_ALLOW_SUPERUSER="1"

FROM ci AS base-pcov-xdebug
ARG PHP_API_VERSION="20240924"
ARG PHP_THREAD_SAFETY="non-zts"
COPY --from=ext-pcov /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/pcov.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/pcov.so
COPY --from=ext-pcov /usr/local/etc/php/conf.d/docker-php-ext-pcov.ini /usr/local/etc/php/conf.d/docker-php-ext-pcov.ini
COPY --from=ext-xdebug /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/xdebug.so /usr/local/lib/php/extensions/no-debug-${PHP_THREAD_SAFETY}-${PHP_API_VERSION}/xdebug.so
COPY --from=ext-xdebug /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini
USER app:runner
ENV COVERAGE="1" \
    COMPOSER_ALLOW_SUPERUSER="1" \
    XDEBUG_MODE="coverage"

FROM composer AS cli
USER app:runner
COPY --chown=app:runner --from=composer /usr/src/app ./
ENTRYPOINT ["./tests/Fixtures/Symfony/app/console"]
CMD ["swoole:server:run"]

FROM base-coverage-xdebug AS coverage-xdebug
USER root:root
RUN echo "memory_limit=256M" > /usr/local/etc/php/php.ini
USER app:runner
ENTRYPOINT ["composer"]
CMD ["unit-code-coverage"]

FROM base-coverage-pcov AS coverage-pcov
USER root:root
RUN echo "memory_limit=256M" > /usr/local/etc/php/php.ini
USER app:runner
ENTRYPOINT ["composer"]
CMD ["unit-code-coverage"]

FROM base-pcov-xdebug AS merge-code-coverage
USER root:root
RUN apk add --no-cache bash
USER app:runner
ENTRYPOINT ["composer"]
CMD ["merge-code-coverage"]

FROM base-coverage-xdebug AS coverage-xdebug-with-retry
ENTRYPOINT ["/bin/bash"]
CMD ["tests/run-feature-tests-code-coverage.sh"]
