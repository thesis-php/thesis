set -eu
export THESIS_SEED=42
sh plain-test.sh
sh run trace.php plain 100 >data/trace.jsonl
for a in solo plain;do sh run wire.php "$a" 10 >>data/wire.jsonl;done
sh check.sh
sh compact.sh
for a in method lean solo detached split local local split; do
    sh run tcp.php "$a" 5000 http forced >>data/pilot.jsonl
done
sh bench.sh
sh repeat.sh
sh cpu.sh
SIZES="1000 5000 15000" POLICIES=forced TYPES=echo sh tcp.sh fiber main solo resume >data/echo.jsonl
for a in resume compact;do timeout 30 sh run edges.php "$a" 200 >>data/edges.jsonl;done
for a in fiber main solo resume compact;do
    for n in 5000 15000;do sh run micro.php "$a" "$n" >>data/burst.jsonl;done
done
sh plain-bench.sh
sh stable.sh
sh mass.sh
