set -eu
for a in solo detached;do sh run expiry.php "$a" 5 >>data/expiry.jsonl;done
for a in solo detached;do sh run soak.php "$a" 5000 http forced >>data/soak.jsonl;done
THESIS_SEED=3701 SUITES="async http-server" sh verify.sh detached >data/seed.log 2>&1
