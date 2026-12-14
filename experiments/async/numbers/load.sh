set -eu
for test in get post mixed; do
    for a in main fast numeric next next numeric fast main; do
        sh jit tcp.php "$a" 32 http auto "$test"
    done
done > data/jit-load.jsonl
for a in main fast fast main; do sh run tcp.php "$a" 32 http auto mixed; done > data/load.jsonl
