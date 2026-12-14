set -eu
THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh plain
THESIS_SEED=3701 sh verify.sh plain
sh run inspect.php plain 0 > data/plain-tree.txt
sh run stress.php plain 500 > data/safety.jsonl
sh run lifetime.php plain 200 >> data/safety.jsonl
for r in 1 2 3; do for a in main plain plain main; do sh run pooled.php "$a" 2048; done; done > data/final-pool.jsonl
for r in 1 2 3; do for a in main plain plain main; do sh run cancel.php "$a" 256; done; done > data/final-cancel.jsonl
for n in 1000 5000 15000; do for a in main plain plain main; do sh run micro.php "$a" "$n"; done; done >data/final-micro.jsonl
for kind in timer deferred; do for a in main plain plain main; do sh run capture.php "$a" 5000 "$kind" 32; done; done >data/final-capture.jsonl
for a in main plain plain main; do sh jit tcp.php "$a" 32 http auto mixed; done > data/final-load.jsonl
TYPES=http POLICIES=forced sh tcp.sh plain main > data/final-http.jsonl
SIZES=15000 POLICIES=auto TYPES=http sh tcp.sh viewed stock > data/final-auto.jsonl
sh run summarize.php
