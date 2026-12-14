set -eu
sh run reach.php main 15000 >data/reach.jsonl
THESIS_SEED=42 sh verify.sh inline body pool simple nested >data/pretest.log
for a in main inline body pool simple nested nested simple pool body inline main; do sh run pooled.php "$a" 2048; done > data/pre-pool.jsonl
for a in main inline body pool simple nested; do
    sh run micro.php "$a" 5000
    sh run graph.php "$a" 5000 deferred >data/"$a"-graph.jsonl
done >data/pre-micro.jsonl
THESIS_SEED=42 sh verify.sh local leaf tree clean split >data/pretest2.log
for a in main local leaf tree clean split split clean tree leaf local main; do sh run pooled.php "$a" 2048; done > data/test-pool.jsonl
for a in main local leaf tree clean split; do sh run micro.php "$a" 5000; done >data/test-micro.jsonl
SIZES=5000 TYPES=http POLICIES=forced sh tcp.sh main body tree clean split >data/early-http.jsonl
