set -eu
for n in 1000 5000 15000;do
    sh run tcp.php plain "$n" http forced >>data/http.jsonl
    sh run tcp.php plain-probe "$n" http auto >>data/auto.jsonl
    sh run tcp.php plain "$n" echo forced >>data/echo.jsonl
done
for i in 1 2;do
    sh run tcp.php plain 5000 http forced >>data/http.jsonl
    sh run tcp.php plain-probe 15000 http auto >>data/repeat.jsonl
done
for a in solo plain main detached plain solo detached main solo plain plain solo;do
    sh jit tcp.php "$a" 32 http auto mixed >>data/final.jsonl
done
for a in plain solo solo plain plain solo;do
    sh run pooled.php "$a" 4096 >>data/extra-pooled.jsonl
    sh run micro.php "$a" 1000 >>data/extra-micro.jsonl
done
for n in 5000 15000;do sh run micro.php plain "$n" >>data/burst.jsonl;done
for a in solo plain main;do sh run pressure.php "$a" 5000 >>data/pressure.jsonl;done
sh run summarize.php
