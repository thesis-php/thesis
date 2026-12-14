set -eu
for arm in "$@"; do
    for suite in ${SUITES:-async}; do
        file="data/$arm-$suite-${THESIS_SEED:-default}.log"
        (cd "$arm" && make test P="$suite") > "$file" 2>&1 || { tail -40 "$file"; exit 1; }
        echo "$file"
        tail -6 "$file"
    done
done
