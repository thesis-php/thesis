set -eu
for a in solo plain plain solo;do
    sh run stable.php "$a-probe" 4000 http auto >>data/stable.jsonl
done
for a in plain solo solo plain;do
    sh run tcp.php "$a" 5000 http forced >>data/paired.jsonl
done
sh run summarize.php
