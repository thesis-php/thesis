set -eu
for order in 'fiber main plain owned anchor' 'anchor owned plain main fiber' 'main anchor fiber plain owned'; do
    for a in $order; do
        sh run pooled.php "$a" 2048 >>data/pooled.jsonl
        sh run micro.php "$a" 5000 >>data/micro.jsonl
        if [ "$a" != fiber ]; then
            sh run cancel.php "$a" 256 >>data/cancel.jsonl
            sh run isolation.php "$a" 5000 32 >>data/isolation.jsonl
            for kind in timer deferred; do sh run capture.php "$a" 5000 "$kind" 32 >>data/capture.jsonl;done
        fi
    done
done
for a in fiber main plain anchor; do
    sh run micro.php "$a" 15000 >>data/micro.jsonl
    if [ "$a" != fiber ]; then
        for n in 1000 15000; do sh run isolation.php "$a" "$n" 32 >>data/isolation.jsonl; done
        sh run isolation.php "$a" 5000 0 >>data/isolation.jsonl
    fi
done
sh run isolation.php wake 5000 32 >>data/isolation.jsonl
