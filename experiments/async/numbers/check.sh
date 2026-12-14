set -eu
for a in flat direct; do sh run spawn.php "$a" 500; sh run stress.php "$a" 500; done > data/check.jsonl
THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh numeric fast direct flat main next
THESIS_SEED=123456 sh verify.sh numeric fast flat direct
THESIS_SEED=3701 sh verify.sh fast direct
