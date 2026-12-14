set -eu
for a in solo detached;do sh run census.php "$a" 5000 http forced >>data/census.jsonl;done
for a in solo detached detached solo;do sh run tcp.php "$a-probe" 15000 http auto >>data/repeat.jsonl;done
for a in solo detached detached solo;do sh jit tcp.php "$a" 32 http auto mixed >>data/mixed.jsonl;done
