#!/bin/sh
# A historical variant contains complete files relative to the frozen main tree.
set -eu
for arm in "$@"; do
    case "$arm" in ''|*[!a-z0-9-]*|-*) exit 2 ;; esac
    source=variants/$arm
    test -d "$source/packages" || { echo "Unknown variant $arm" >&2; exit 2; }
    mkdir "$arm"
    cp -R main/. "$arm/"
    if test -f "$source/removed.txt"; then
        mkdir -p "$arm/var/removed"
        while read -r file; do
            case "$file" in *..*) exit 2 ;; packages/*/src/*.php) ;; *) exit 2 ;; esac
            mv "$arm/$file" "$arm/var/removed/"
        done <"$source/removed.txt"
    fi
    cp -R "$source/packages/." "$arm/packages/"
    touch "$arm/vendor"
done
