set -eu
for size in 1000 5000 15000; do
    for arm in main ticket next next ticket main main next next main; do
        sh run micro.php "$arm" "$size"
    done
done > data/more.jsonl
for test in get post mixed; do
    for arm in main next next main main next next main; do
        sh run tcp.php "$arm" 32 http auto "$test"
    done
done > data/load.jsonl
TYPES=echo sh tcp.sh next > data/echo.jsonl
