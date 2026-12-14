set -eu
(cd compact && make phpstan PATHS="packages/async packages/io packages/net packages/http-server") >data/compact-phpstan.log 2>&1
sh run checkPark.php compact 300 >data/compact-park.jsonl
SUITES="async async-trace io net http-server http" sh verify.sh compact >data/compact-tests.log
for a in compact resume resume compact;do sh run tcp.php "$a" 5000 http forced >>data/wiring.jsonl;done
for a in compact resume resume compact;do sh jit tcp.php "$a" 32 http auto mixed >>data/pair.jsonl;done
