set -eu
for arm in "$@"; do
    case $arm in
        stock) changes="";;
        next|probe) changes="ticket compact isolate registry transport";;
        numeric|counted) changes="numeric transport";;
        fast|sampled) changes="fast transport";;
        kernel) changes="fast";;
        packed|watch) changes="packed transport";;
        weak) changes="weak transport";;
        direct) changes="direct transport";;
        flat) changes="flat transport";;
        *) exit 2;;
    esac
    mkdir "$arm"
    cp -R main/. "$arm/"
    for part in $changes; do
        patch -s -d "$arm" -p1 < patches/"$part".diff
    done
    case $arm in
        stock|probe|counted|sampled|watch)
            sed -i '/$this->tickId = str_increment/i\                \\Probe::tick();' "$arm/packages/async/src/Internal/Loop.php"
            ;;
    esac
    touch "$arm/vendor"
done
