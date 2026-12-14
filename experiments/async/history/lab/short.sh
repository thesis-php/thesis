set -eu
for test in get post mixed; do
    for arm in main ticket runtime next next runtime ticket main; do
        sh jit tcp.php "$arm" 32 http auto "$test"
    done
done > data/short.jsonl
SUITES="async async-trace net http-server http io" THESIS_SEED=42 sh verify.sh ticket runtime > data/short-tests.log
sh run summarize.php
