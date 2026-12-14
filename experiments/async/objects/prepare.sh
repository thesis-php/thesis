set -eu
for arm in "$@"; do
    mkdir "$arm"
    cp -R main/. "$arm/"
    case $arm in
        stock) part="";;
        viewed) part="plain";;
        brief) part="small";;
        *) part="$arm";;
    esac
    if [ -n "$part" ]; then
        patch -s -d "$arm" -p1 < patches/"$part".diff
    fi
    case $arm in
        stock|brief|viewed)
            sed -i '/$this->tickId = str_increment/i\                \\Probe::tick();' "$arm/packages/async/src/Internal/Loop.php"
            ;;
    esac
    touch "$arm/vendor"
done
