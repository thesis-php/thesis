# Idle HTTP connection experiment

Keep probes, fixtures and sources in the lab. Run benchmarks on separate trees of the documented commits.
Keep PHP code readable. A handler can suspend at any point, so only drop the worker after a complete exchange and an unsuccessful nonblocking idle read. Never park inside a shield.
A restartable closure must call park last and check cancellation after releasing its pending registration on reentry.
Keep a strong owner of each pending operation. Do not retain the current Fiber past a park.
Compare logical task identity, the order of wakes, and the last deadline after spurious readiness.
Measure the total collector time, the worst interval and the cost of the same workload without a collection separately.
Never mix fresh measurements with published JSONL files.
