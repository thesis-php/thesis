set -eu
for order in 'fiber main solo guarded pull detached' 'detached pull guarded solo main fiber' 'main solo guarded detached pull fiber';do
    for a in $order;do
        sh run pooled.php "$a" 4096 >>data/pooled.jsonl
        sh run micro.php "$a" 1000 >>data/micro.jsonl
    done
done
