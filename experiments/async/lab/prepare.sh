set -eu
for arm in "$@"; do
    mkdir -p "$arm"
    cp -R main/. "$arm/"
    case $arm in
        both) changes="direct compact";;
        core) changes="direct compact isolate";;
        indexed) changes="direct compact isolate tree";;
        full) changes="direct compact isolate tree transport";;
        next|probe) changes="ticket compact isolate registry transport";;
        runtime) changes="ticket compact isolate registry";;
        timed) changes="ticket compact isolate registry deadlines";;
        lean) changes="ticket compact isolate bucket transport";;
        stock) changes="";;
        edge) changes="direct compact isolate transport";;
        *) changes="$arm";;
    esac
    for part in $changes; do
        patch -s -d "$arm" -p1 < patches/"$part".diff
    done
    touch "$arm/vendor"
done
for arm in "$@"; do
    case $arm in
        stock|probe)
            sed -i '/$this->tickId = str_increment/i\                \\Probe::tick();' "$arm/packages/async/src/Internal/Loop.php"
            ;;
    esac
done
