set -eu
for arm in "$@"; do
    mkdir "$arm"
    cp -R main/. "$arm/"
    case $arm in
        stock) changes="";;
        viewed|plain) changes=plain;;
        solo|compactprobe) changes="plain anchor compact";;
        lanes) changes="plain anchor lanes";;
        tracked) changes="plain anchor";;
        owned|wake|anchor) changes="plain $arm";;
        *) exit 1;;
    esac
    for part in $changes; do patch -s -d "$arm" -p1 < patches/"$part".diff; done
    case $arm in
        stock|viewed|tracked|compactprobe)
            sed -i '/$this->tickId = str_increment/i\                \\Probe::tick();' "$arm/packages/async/src/Internal/Loop.php"
            ;;
    esac
    touch "$arm/vendor"
done
