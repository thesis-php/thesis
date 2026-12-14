set -eu
SIZES=5000 TYPES=http POLICIES=forced sh tcp.sh main runtime timed transport next next transport timed runtime main > data/ablation.jsonl
for arm in main next next main; do
    sh run meter.php "$arm" 15000 http auto
done > data/meter.jsonl
