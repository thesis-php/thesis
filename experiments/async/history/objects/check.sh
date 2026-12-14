set -eu
arms="main small named sparse"
THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh $arms
THESIS_SEED=3701 sh verify.sh small named sparse
for a in $arms; do sh run stress.php "$a" 500; done > data/stress.jsonl
for a in $arms; do sh run lifetime.php "$a" 200; done > data/lifetime.jsonl
