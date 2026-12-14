set -eu
for a in flat direct; do
    for b in "$a" "$a-spawn" "$a-spawn" "$a"; do sh run pooled.php "$b" 2048; done
done > data/extra-pool.jsonl
for r in 1 2 3; do
    for a in main fast weak direct numeric flat fiber fiber flat numeric direct weak fast main; do
        sh run micro.php "$a" 50000 io
    done
done > data/io.jsonl
for a in main fast flat direct direct-spawn flat-spawn flat-spawn direct-spawn direct flat fast main; do
    sh run micro.php "$a" 5000
done > data/extra-micro.jsonl
for a in main next fast numeric flat numeric-spawn flat-spawn fast-spawn; do
    sh run waves.php "$a" 256
done > data/waves.jsonl
SIZES=15000 POLICIES=forced TYPES=http sh tcp.sh direct weak kernel main weak direct > data/final-http.jsonl
SIZES=15000 POLICIES=auto TYPES=http sh tcp.sh direct weak main > data/final-auto.jsonl
SIZES=15000 POLICIES=forced TYPES=echo sh tcp.sh direct weak main > data/final-echo.jsonl
for a in main direct weak weak direct main; do sh jit tcp.php "$a" 32 http auto mixed; done > data/final-load.jsonl
sh run summarize.php
