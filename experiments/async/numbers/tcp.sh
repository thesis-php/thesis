set -eu
for size in ${SIZES:-1000 5000 15000}; do
    for policy in ${POLICIES:-forced auto}; do
        for type in ${TYPES:-echo http}; do
            for arm in "$@"; do
                if [ "$type:$arm" = http:fiber ]; then continue; fi
                echo "$arm $size $type $policy" >&2
                timeout 120 sh run tcp.php "$arm" "$size" "$type" "$policy"
            done
        done
    done
done
