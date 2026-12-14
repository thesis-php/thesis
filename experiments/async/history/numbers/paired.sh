set -eu
order="main weak weak main weak main main weak main weak weak main"
for a in $order; do sh run cancel.php "$a" 256; done > data/cancel.jsonl
for a in $order; do sh run pooled.php "$a" 2048; done > data/paired-pool.jsonl
for a in main weak weak main; do sh run micro.php "$a" 15000; done > data/paired-micro.jsonl
for a in weak main main weak; do sh jit tcp.php "$a" 32 http auto mixed; done > data/paired-load.jsonl
sh run summarize.php
