ARG PHP_TAG=8.6-nts
FROM php:${PHP_TAG}-trixie AS base

ENV LC_ALL=C.UTF-8 COMPOSER_HOME=/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip make libnss-wrapper \
    && rm -rf /var/lib/apt/lists/* \
    && git config --system --add safe.directory /workspace

COPY --from=composer/composer:2-bin /composer /usr/local/bin/composer

# test-alone runs the signal tests on older PHP too. Make passes the host UID and GID.
RUN docker-php-ext-install pcntl \
    && mkdir -p /composer/cache \
    && chmod 1777 /composer /composer/cache /home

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
    && apt-get install -y --no-install-recommends libicu-dev libonig-dev libicu76 libonig5 \
    && docker-php-ext-install -j"$(nproc)" mbstring sockets intl \
    && apt-get purge -y --auto-remove libicu-dev libonig-dev \
    && rm -rf /var/lib/apt/lists/*

# The PHP 8.6 image has no PECL. Build Xdebug with the same tools as the bundled extensions.
RUN curl -fsSL --retry 3 https://codeload.github.com/xdebug/xdebug/tar.gz/3.6.0alpha1 -o /tmp/xdebug.tar.gz \
    && mkdir -p /usr/src/php/ext/xdebug \
    && tar -xzf /tmp/xdebug.tar.gz -C /usr/src/php/ext/xdebug --strip-components=1 \
    && docker-php-ext-install -j"$(nproc)" xdebug \
    && docker-php-source delete \
    && rm /tmp/xdebug.tar.gz

COPY <<EOF /usr/local/etc/php/conf.d/00-xdebug.ini
xdebug.mode=off
xdebug.client_host=host.docker.internal
xdebug.log=/tmp/xdebug.log
EOF

USER 1000:1000
