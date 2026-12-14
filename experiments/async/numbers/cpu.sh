set -eu
for a in fast numeric; do sh run spawn.php "$a" 500; done > data/spawn.jsonl
for a in main next fast numeric; do sh run stress.php "$a" 500; done > data/stress.jsonl
pair="main fast numeric next fiber numeric-spawn fast-spawn fast-spawn numeric-spawn fiber next numeric fast main"
for round in 1 2 3; do
    for a in $pair; do sh run pooled.php "$a" 2048; done
done > data/pooled.jsonl
for size in 5000 1000 15000; do
    for a in $pair; do sh run micro.php "$a" "$size"; done
done > data/micro.jsonl
for mode in deferred timer; do
    for a in main fast numeric next; do sh run graph.php "$a" 5000 "$mode"; done
done > data/graph.jsonl
