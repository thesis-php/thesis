#!/bin/sh
set -eu
lab=/repo/experiments/async
mkdir /tmp/lab
cd /tmp/lab
ln -s /results data
cp "$lab/bench/"*.php "$lab/bench/run" "$lab/bench/jit" "$lab/bench/verify.sh" .
prepare() {
    name=$1
    if [ "$name" = fiber ]; then name=main; fi
    test ! -d "$name" || return 0
    mkdir "$name"
    cp -R /repo/packages /repo/tools /repo/vendor /repo/*.php /repo/Makefile /repo/composer.* "$name/"
    mkdir "$name/var"
    for package in async net io http-server; do
        mv "$name/packages/$package/src" "$name/var/$package"
        cp -R "$lab/variants/$name/$package/src" "$name/packages/$package/"
    done
    (
        cd "$name"
        find packages -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum >"/results/$name.sha256"
        composer dump-autoload --no-plugins --no-scripts --quiet
        touch vendor
    )
}
prepare "$2"
prepare "$3"
sha256sum /repo/composer.lock >data/lock.sha256
engine=run
if [ "$4" = mixed ]; then
    engine=jit
fi
if [ -r /sys/fs/cgroup/cpu.stat ]; then cat /sys/fs/cgroup/cpu.stat >data/cpu-before.txt; fi
sh "$engine" environment.php >data/environment.json
case "$1" in
    test|smoke)
        if [ "$1" = test ]; then
            SUITES="async async-trace io net http-server http" sh verify.sh "$2"
            for script in stress ownership lifetime; do
                timeout 60 sh run "$script.php" "$2" 100 >"data/$script.jsonl"
            done
        fi
        if grep -Fq 'function park(Suspension' "$2/packages/async/src/Internal/Task.php"; then
            for script in checkPark edges trace; do
                timeout 60 sh run "$script.php" "$2" 20 >"data/$script.jsonl"
            done
        fi
        timeout 60 sh run expiry.php "$2" 2 >data/expiry.jsonl
        timeout 60 sh run wire.php "$2" 2 >data/wire.jsonl
        sh run tcp.php "$2" 1000 http forced >data/smoke.jsonl
        head -n 1 data/smoke.jsonl ;;
    compare)
        case "$4" in
            auto|stable)
                for name in "$2" "$3"; do
                    path="$name/packages/async/src/Internal/Loop.php"
                    if ! grep -Fq '\Probe::tick();' "$path"; then
                        sed -i '/$this->tickId = str_increment/i\                \\Probe::tick();' "$path"
                    fi
                    grep -Fq '\Probe::tick();' "$path"
                done ;;
        esac
        sh run compare.php "$2" "$3" "$4" "$5" "$6" >data/summary.txt
        cat data/summary.txt ;;
esac
if [ -r /sys/fs/cgroup/cpu.stat ]; then cat /sys/fs/cgroup/cpu.stat >data/cpu-after.txt; fi
