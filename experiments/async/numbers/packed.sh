set -eu
sh run spawn.php packed 500 > data/packed-tests.jsonl
sh run stress.php packed 500 >> data/packed-tests.jsonl
sh run lifetime.php packed 200 >> data/packed-tests.jsonl
THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh packed
THESIS_SEED=3701 sh verify.sh packed
order="main packed packed main packed main main packed main packed packed main"
for a in $order; do sh run cancel.php "$a" 256; done > data/packed-cancel.jsonl
for a in $order; do sh run pooled.php "$a" 2048; done > data/packed-pool.jsonl
for a in main packed packed-spawn packed-spawn packed main; do sh run micro.php "$a" 15000; done > data/packed-micro.jsonl
for a in main packed packed main; do sh jit tcp.php "$a" 32 http auto mixed; done > data/packed-load.jsonl
SIZES=15000 POLICIES=forced TYPES=http sh tcp.sh packed main > data/packed-http.jsonl
sh run summarize.php
