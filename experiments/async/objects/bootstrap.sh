#!/bin/sh
# Run in a fresh copy of the lab. Only the archived tree is patched.
set -eu
repo=$(cd "$1" && pwd)
revision=28e917d05b3c52c4a9a6d2668ea495fa30a97687
test "$(git -C "$repo" rev-parse "$revision^{commit}")" = "$revision"
test -f "$repo/vendor/autoload.php"
mkdir main
git -C "$repo" archive "$revision" | tar -xf - -C main
cp -R "$repo/vendor" main/
mkdir -p main/var data
sh container.sh sh -ec 'cd main && composer dump-autoload --no-plugins --no-scripts && touch vendor'
sh prepare.sh inline body pool simple nested local leaf tree clean split small named sparse plain stock brief viewed
