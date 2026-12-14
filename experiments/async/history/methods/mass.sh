set -eu
for a in solo plain main main plain solo;do
    sh run micro.php "$a" 15000 >>data/burst.jsonl
done
sh run summarize.php
