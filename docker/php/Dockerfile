ARG PHP_TAG=8.6-nts
FROM php:${PHP_TAG}-trixie AS php-build

# test-alone runs the signal tests on older PHP too.
RUN docker-php-ext-install pcntl

FROM php-build AS dev-build
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libonig-dev \
    && docker-php-ext-install -j"$(nproc)" bcmath mbstring sockets intl

# The Kafka test suite exercises the same optional codecs as the brokers.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libsnappy-dev liblz4-dev libzstd-dev \
    && for spec in snappy:0.2.3 lz4:0.8.2 zstd:0.19.1; do \
        ext=${spec%:*}; \
        curl -fsSL --retry 3 "https://codeload.github.com/kjdev/php-ext-$ext/tar.gz/${spec#*:}" -o /tmp/ext.tar.gz \
        && mkdir -p "/usr/src/php/ext/$ext" \
        && tar -xzf /tmp/ext.tar.gz -C "/usr/src/php/ext/$ext" --strip-components=1 || exit 1; \
    done \
    && docker-php-ext-configure snappy --with-snappy-includedir=/usr \
    && docker-php-ext-configure lz4 --with-lz4-includedir=/usr \
    && docker-php-ext-configure zstd --with-libzstd \
    && docker-php-ext-install -j"$(nproc)" snappy lz4 zstd

# The PHP 8.6 image has no PECL. Build Xdebug with the same tools as the bundled extensions.
RUN curl -fsSL --retry 3 https://codeload.github.com/xdebug/xdebug/tar.gz/3.6.0alpha1 -o /tmp/xdebug.tar.gz \
    && mkdir -p /usr/src/php/ext/xdebug \
    && tar -xzf /tmp/xdebug.tar.gz -C /usr/src/php/ext/xdebug --strip-components=1 \
    && docker-php-ext-install -j"$(nproc)" xdebug

# Match the PHP build's Debian release. Starting fresh keeps the compiler and PHP sources out of the image.
FROM debian:trixie-slim AS base
ENV LC_ALL=C.UTF-8 COMPOSER_HOME=/composer PHP_INI_DIR=/usr/local/etc/php

# PHP before 8.6 links mbstring into the CLI and needs libonig5 even without the dev extensions.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates curl git unzip make libnss-wrapper \
        libargon2-1 libcurl4t64 libonig5 libreadline8t64 libsodium23 libsqlite3-0 libssl3t64 libxml2 zlib1g \
    && rm -rf /var/lib/apt/lists/* \
    && git config --system --add safe.directory /workspace \
    && mkdir -p /composer/cache \
    && chmod 1777 /composer /composer/cache /home

COPY --from=php-build /usr/local/bin/php /usr/local/bin/docker-php-entrypoint /usr/local/bin/
COPY --from=php-build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=php-build /usr/local/etc/php/ /usr/local/etc/php/
COPY --from=composer/composer:2-bin /composer /usr/local/bin/composer

# Compose starts us as the host UID:GID. Give it a name without running as root.
COPY --chmod=755 <<'EOF' /usr/local/bin/thesis-entrypoint
#!/bin/sh
set -eu
uid=$(id -u)
gid=$(id -g)
if [ "$uid" != 0 ]; then
    export HOME=/home/dev USER=dev LOGNAME=dev
    mkdir -p -m 700 "$HOME"
    export NSS_WRAPPER_PASSWD="$HOME/.passwd" NSS_WRAPPER_GROUP="$HOME/.group"
    { echo "dev:x:$uid:$gid::$HOME:/bin/bash"; cat /etc/passwd; } > "$NSS_WRAPPER_PASSWD"
    { echo "dev:x:$gid:"; cat /etc/group; } > "$NSS_WRAPPER_GROUP"
    export LD_PRELOAD="libnss_wrapper.so${LD_PRELOAD:+:$LD_PRELOAD}"
fi
exec docker-php-entrypoint "$@"
EOF
ENTRYPOINT ["thesis-entrypoint"]
CMD ["php", "-a"]
USER 1000:1000

FROM base AS dev
USER root
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu76 libsnappy1v5 liblz4-1 libzstd1 \
    && rm -rf /var/lib/apt/lists/*

COPY --from=dev-build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=dev-build /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY <<EOF /usr/local/etc/php/conf.d/00-xdebug.ini
xdebug.mode=off
xdebug.client_host=host.docker.internal
xdebug.log=/tmp/xdebug.log
EOF

USER 1000:1000
