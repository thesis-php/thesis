set -eu
for a in main plain anchor owned wake; do
    sh run ownership.php "$a" 200 >>data/ownership.jsonl
    sh run stress.php "$a" 500 >>data/stress.jsonl
    sh run lifetime.php "$a" 300 >>data/lifetime.jsonl
done
