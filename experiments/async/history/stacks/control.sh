set -eu
for order in 'anchor main' 'main anchor' 'anchor main'; do
    for a in $order; do sh run pressure.php "$a" 0 >>data/pressure.jsonl;done
done
for a in anchor main main anchor;do sh run pressure.php "$a" 15000 >>data/pressure.jsonl;done
for a in main anchor solo solo anchor main main solo anchor; do
    sh run micro.php "$a" 50000 io >>data/io-control.jsonl
    sh run pooled.php "$a" 4096 >>data/pooled.jsonl
done
sh run summarize.php
