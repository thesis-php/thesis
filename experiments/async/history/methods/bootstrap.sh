#!/bin/sh
set -eu
repo=$(cd "$1" && pwd)
test -f "$repo/vendor/autoload.php"
mkdir -p data
for arm in main solo; do
    rev=28e917d05b3c52c4a9a6d2668ea495fa30a97687
    if [ "$arm" = solo ]; then rev=abd8c4dc8b1e5b1ad29fb0a17d480eac944a0097; fi
    git -C "$repo" cat-file -e "$rev^{commit}"
    mkdir "$arm"
    git -C "$repo" archive "$rev" | tar -xf - -C "$arm"
    cmp "$repo/composer.lock" "$arm/composer.lock"
    cp -R "$repo/vendor" "$arm/"
    mkdir -p "$arm/var"
done
sh container.sh sh -ec 'for arm in main solo; do (cd "$arm" && composer dump-autoload --no-plugins --no-scripts && touch vendor);done'
sh prepare.sh detached resume method lean local split compact plain
sh probe.sh
