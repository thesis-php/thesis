set -eu
for size in 1000 5000 15000; do
    for wait in timer deferred; do
        for arm in main next lean; do
            sh run graph.php "$arm" "$size" "$wait"
        done
    done
done > data/graph.jsonl
for arm in main next lean lean next main main lean next next lean main; do
    sh run micro.php "$arm" 5000
done > data/buckets.jsonl
SIZES=5000 TYPES=http POLICIES=forced sh tcp.sh lean next next lean > data/bucket-http.jsonl
