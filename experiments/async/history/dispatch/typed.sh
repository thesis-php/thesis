set -eu
(cd typed && make phpstan PATHS="packages/async packages/io packages/net packages/http-server") >data/typed-phpstan.log 2>&1
SUITES="async async-trace net http-server http io" sh verify.sh typed >data/typed-tests.log 2>&1
sh run checkSteps.php typed 150 >data/typed-race.log
sh run expiry.php typed 5 >data/typed-expiry.jsonl
sh run census.php typed 5000 http forced >data/typed-census.jsonl
