set -eu
for test in get post mixed; do
    for arm in main next next main main next next main; do
        sh jit tcp.php "$arm" 32 http auto "$test"
    done
done > data/jit-load.jsonl
for arm in main next next main; do
    sh jit tcp.php "$arm" 15000 http auto
done > data/jit-large.jsonl
