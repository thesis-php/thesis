set -eu
THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh solo lanes >data/stream-tests.log 2>&1 || { tail -18 data/stream-tests.log; exit 1; }
for a in solo lanes; do
    sh run stress.php "$a" 500 >>data/stress.jsonl
    sh run lifetime.php "$a" 300 >>data/lifetime.jsonl
    sh run ownership.php "$a" 200 >>data/ownership.jsonl
done
for order in 'anchor solo lanes' 'lanes solo anchor' 'solo lanes anchor'; do
    for a in $order; do
        sh run micro.php "$a" 50000 io >>data/io.jsonl
        sh run tcp.php "$a" 5000 http forced >>data/stream.jsonl
    done
done
SIZES=15000 POLICIES=forced TYPES="echo http" sh tcp.sh solo lanes >data/large.jsonl
for a in main solo anchor anchor solo main; do sh jit tcp.php "$a" 32 http auto mixed >>data/pairs.jsonl;done
