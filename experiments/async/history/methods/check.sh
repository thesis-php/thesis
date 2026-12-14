set -eu
export THESIS_SEED=42
timeout 30 sh run checkPark.php resume 300 >data/park.jsonl
sh run stress.php resume 500 >data/stress.jsonl
sh run ownership.php resume 200 >data/ownership.jsonl
sh run lifetime.php resume 300 >data/lifetime.jsonl
for script in order interrupt release;do
    for a in solo resume;do sh run "$script.php" "$a" 0; done >data/"$script".jsonl
done
SUITES="async async-trace io net http-server http" sh verify.sh resume >data/resume-tests.log
THESIS_SEED=3701 SUITES="async http-server" sh verify.sh resume >data/seed.log
for a in solo detached resume;do sh run expiry.php "$a" 5 >>data/expiry.jsonl;done
for a in solo resume;do sh run soak.php "$a" 5000 http forced >>data/soak.jsonl;done
