set -eu
export THESIS_SEED=42
for arm in solo immediate pull; do sh run order.php "$arm" 0; done >data/order.jsonl
for script in interrupt release; do
    for arm in solo pull guarded; do sh run "$script.php" "$arm" 0; done >data/"$script".jsonl
done
# This is a deliberately broken negative control. Its suite did not finish in 25 seconds.
timeout 25 sh verify.sh immediate >data/immediate-check.log 2>&1 || echo "immediate negative control exited with $?"
SUITES="async async-trace net http-server http io" sh verify.sh steps pull detached guarded
for arm in steps detached; do timeout 30 sh run checkSteps.php "$arm" 150 >data/"$arm"-race.log; done
for arm in detached guarded steps; do
    sh run stress.php "$arm" 500 >>data/stress.jsonl
    sh run ownership.php "$arm" 200 >>data/ownership.jsonl
    sh run lifetime.php "$arm" 300 >>data/lifetime.jsonl
done
