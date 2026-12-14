#!/bin/sh
set -eu
test ! -e data/micro.jsonl || { echo "Use a fresh data directory" >&2; exit 1; }
THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh main plain anchor owned >data/packages.log
THESIS_SEED=42 sh verify.sh wake >data/wake-check.log
THESIS_SEED=3701 sh verify.sh anchor plain owned >data/extra.log
sh safety.sh
sh cpu.sh
sh net.sh
sh streams.sh
sh pressure.sh
sh control.sh
