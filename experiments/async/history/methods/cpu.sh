set -eu
for order in 'fiber main solo resume detached' 'detached resume solo main fiber' 'main solo resume detached fiber';do
    for a in $order;do
        sh run pooled.php "$a" 4096 >>data/pooled.jsonl
        sh run micro.php "$a" 1000 >>data/micro.jsonl
    done
done
