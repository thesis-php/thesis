set -eu
THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh main next > data/locked-tests.log
sh run stress.php next 1000 > data/locked-stress.log
for arm in main next next main; do
    sh run micro.php "$arm" 15000
done > data/locked-micro.jsonl
SIZES="5000 15000" TYPES=http POLICIES=forced sh tcp.sh main next next main > data/locked.jsonl
SIZES=15000 TYPES=http POLICIES=auto sh tcp.sh stock probe probe stock > data/locked-auto.jsonl
sh run summarize.php
