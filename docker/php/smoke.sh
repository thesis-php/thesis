#!/bin/sh
set -eu

image=${1:?Usage: smoke.sh <image> <version>}
version=${2:?Usage: smoke.sh <image> <version>}

docker run --rm -i --user 501:20 "$image" sh -eux <<'SH'
    test "$(whoami)" = dev
    test "$(id -u dev)" = 501
    test "$(id -g dev)" = 20
    test -w "$HOME"
    test -w /composer/cache
    test -x /bin/bash
    composer --version
    git --version
    make --version
    unzip -v >/dev/null
    startup=$(php -r '' 2>&1)
    test -z "$startup"
    php --ri pcntl
SH

if [ "$version" = dev ]; then
    docker run --rm -i "$image" sh -eux <<'SH'
        php --ri bcmath
        php --ri intl
        php --ri mbstring
        php --ri sockets
        php --ri snappy
        php --ri lz4
        php --ri zstd
        php --ri xdebug
        php -r 'exit(PHP_ZTS || xdebug_info("mode") !== [] ? 1 : 0);'
SH
fi

case "$version" in
    dev|8.6) ;;
    *) exit 0 ;;
esac

# Install strace only in this disposable container. Epoll alone does not guarantee sub-millisecond waits.
docker run --rm -i --user root "$image" sh -eu <<'SH'
    apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -qq --no-install-recommends strace >/dev/null
    strace -o /tmp/poll.trace -e trace=epoll_pwait2 php -r '
        $poll = new Io\Poll\Context();
        if ($poll->getBackend() !== Io\Poll\Backend::Epoll) {
            throw new Error("Expected epoll, got {$poll->getBackend()->name}");
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            throw new Error("Could not create a socket pair");
        }

        $watcher = $poll->add(new StreamPollHandle($pair[0]), [Io\Poll\Event::Read]);
        $poll->wait(Time\Duration::fromMicroseconds(500));
    '
    cat /tmp/poll.trace
    grep -Eq '^epoll_pwait2\(.*tv_nsec=500000\}.*\) += 0$' /tmp/poll.trace
SH
