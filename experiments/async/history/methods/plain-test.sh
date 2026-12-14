set -eu
(cd plain && make phpstan PATHS="packages/async packages/io packages/net packages/http-server") >data/plain-phpstan.log 2>&1
export THESIS_SEED=42
for pair in "checkPark 300" "edges 200" "stress 500" "ownership 200" "lifetime 300" "expiry 5" "order 0" "release 0" "interrupt 0";do
    set -- $pair
    timeout 60 sh run "$1.php" plain "$2" >"data/plain-$1.jsonl"
done
SUITES="async async-trace io net http-server http" sh verify.sh plain >data/plain-tests.log
THESIS_SEED=3701 SUITES="async http-server" sh verify.sh plain >data/plain-seed.log
sh run census.php plain 5000 http forced >>data/census.jsonl
sh run soak.php plain 5000 http forced >>data/soak.jsonl
