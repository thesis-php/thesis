set -eu
a="main small named sparse fiber fiber sparse named small main"
for r in 1 2 3; do for x in $a; do sh run pooled.php "$x" 2048; done; done >data/pooled.jsonl
for r in 1 2 3; do for x in main small named sparse sparse named small main; do sh run cancel.php "$x" 256; done; done >data/cancel.jsonl
for n in 1000 5000 15000; do for x in $a; do sh run micro.php "$x" "$n"; done; done >data/micro.jsonl
for x in main small named sparse; do sh run graph.php "$x" 5000 deferred; done > data/graph.jsonl
