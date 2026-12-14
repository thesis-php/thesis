set -eu
THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh weak
for a in main fast weak direct numeric flat; do sh run lifetime.php "$a" 200; done > data/lifetime.jsonl
sh run stress.php weak 500 > data/weak.jsonl
sh run spawn.php weak 500 >> data/weak.jsonl
