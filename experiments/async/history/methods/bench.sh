set -eu
for order in 'main solo detached resume' 'solo resume detached main' 'main detached resume solo'; do
    for a in $order; do
        sh run tcp.php "$a" 5000 http forced >>data/http.jsonl
    done
done
for n in 1000 15000; do
    for a in main solo detached resume; do sh run tcp.php "$a" "$n" http forced >>data/http.jsonl;done
done
for n in 1000 5000 15000; do
    for a in resume detached solo main; do sh run tcp.php "$a-probe" "$n" http auto >>data/auto.jsonl;done
done
for a in solo detached resume resume detached solo; do sh jit tcp.php "$a" 32 http auto mixed >>data/mixed.jsonl;done
