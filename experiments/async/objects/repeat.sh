set -eu
for a in plain main main plain plain main; do sh run shape.php "$a" 4096 1; done > data/repeat-shape.jsonl
SIZES=15000 POLICIES=forced TYPES=http sh tcp.sh main plain plain main >data/repeat-http.jsonl
sh run summarize.php
