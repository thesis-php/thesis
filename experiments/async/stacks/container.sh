#!/bin/sh
set -eu
exec docker run --rm --network none --ulimit nofile=16384:16384 \
    -e IN_CONTAINER=true -e XDEBUG_MODE=off -v "$PWD:/lab" -w /lab ghcr.io/phpyh/php:8.6 "$@"
