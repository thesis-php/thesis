set -eu
for a in main plain anchor solo; do sh run inspect.php "$a" 0 >data/"$a"-tree.txt; done
for order in 'main plain anchor' 'anchor plain main' 'plain main anchor'; do
    for a in $order; do sh run pressure.php "$a" 5000 >>data/pressure.jsonl;done
done
for a in main anchor;do sh run pressure.php "$a" 15000 >>data/pressure.jsonl;done
TYPES=http POLICIES=auto sh tcp.sh compactprobe >data/solo-auto.jsonl
THESIS_SEED=3701 sh verify.sh solo lanes >data/stream-extra.log 2>&1
