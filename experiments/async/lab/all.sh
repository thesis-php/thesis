#!/bin/sh
# The main, next, stock and probe directories are created by bootstrap.sh.
set -eu
sh prepare.sh direct slot tree compact both isolate core indexed edge full ticket lean runtime timed transport
sh container.sh sh -ec '
    sh verify.sh main direct slot tree compact both isolate core indexed edge full ticket lean runtime timed transport next
    THESIS_SEED=42 SUITES="async async-trace net http-server http io" sh verify.sh main next
    THESIS_SEED=3701 sh verify.sh next
    THESIS_SEED=123456 sh verify.sh next
    for arm in main slot direct ticket core next lean; do sh run stress.php "$arm" 500; done > data/stress.jsonl
    sh micro.sh > data/micro.jsonl
    sh tcp.sh fiber main both > data/tcp.jsonl
    SIZES=5000 POLICIES=forced sh tcp.sh isolate core indexed > data/screen.jsonl
    SIZES=5000 TYPES=http POLICIES=forced sh tcp.sh full edge main > data/http-screen.jsonl
    TYPES=http POLICIES=forced sh tcp.sh main next next main > data/paired.jsonl
    TYPES=http POLICIES=auto sh tcp.sh stock probe probe stock > data/auto.jsonl
    TYPES=http POLICIES=early sh tcp.sh probe probe > data/early.jsonl
    sh more.sh
    sh graph.sh
    sh jit.sh
    sh extra.sh
    sh ablation.sh
    sh short.sh
    sh run summarize.php
'
