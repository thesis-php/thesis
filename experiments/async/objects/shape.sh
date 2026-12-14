set -eu
for w in 1 8 64; do
    for a in main plain sparse small; do
        sh run shape.php "$a" 4096 "$w"
    done
done > data/shape.jsonl
sh run summarize.php
