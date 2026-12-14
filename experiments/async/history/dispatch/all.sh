set -eu
test ! -f data/http.jsonl || { echo "Use a fresh data directory"; exit 1; }
sh check.sh
for a in solo steps detached; do sh run tcp.php "$a" 5000 http forced;done >data/compare.jsonl
sh cpu.sh
sh bench.sh
sh repeat.sh
sh service.sh
sh typed.sh
sh run summarize.php
