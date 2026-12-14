set -eu
for a in main packed packed-spawn fiber fiber packed-spawn packed main main packed-spawn packed fiber fiber packed packed-spawn main; do sh run pooled.php "$a" 2048; done > data/confirm-pool.jsonl
for a in main packed packed main packed main main packed main packed packed main; do sh run micro.php "$a" 50000 io; done > data/confirm-io.jsonl
TYPES=http POLICIES=auto sh tcp.sh watch stock > data/confirm-auto.jsonl
SIZES="1000 5000" TYPES=http POLICIES=forced sh tcp.sh packed main > data/confirm-http.jsonl
sh run summarize.php
