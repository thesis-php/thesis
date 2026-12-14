set -eu
for arm in stock probe probe stock stock probe probe stock; do
    sh run ramp.php "$arm" 4000 http auto
done > data/ramp.jsonl
for block in 1 2 3 4; do
    for arm in fiber main ticket next lean lean next ticket main fiber; do
        sh run pooled.php "$arm" 2048
    done
done > data/pooled.jsonl
