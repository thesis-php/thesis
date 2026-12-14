set -eu
for a in main small named sparse; do sh run inspect.php "$a" 0 >data/"$a"-tree.txt; done
for kind in timer deferred; do
    for w in 0 32; do
        for a in main body small named sparse; do sh run capture.php "$a" 5000 "$kind" "$w"; done
    done
done > data/capture.jsonl
TYPES=http POLICIES=forced sh tcp.sh main small named sparse >data/http.jsonl
TYPES=http POLICIES=auto sh tcp.sh stock brief >data/auto.jsonl
for a in main small small main; do sh jit tcp.php "$a" 32 http auto mixed; done >data/load.jsonl
SIZES=15000 POLICIES=forced TYPES=echo sh tcp.sh fiber main small >data/echo.jsonl
sh run summarize.php
