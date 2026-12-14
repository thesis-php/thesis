set -eu
TYPES=http POLICIES=forced sh tcp.sh main plain anchor >data/http.jsonl
TYPES=http POLICIES=auto sh tcp.sh tracked viewed stock >data/auto.jsonl
TYPES=echo POLICIES=forced sh tcp.sh fiber main plain anchor >data/echo.jsonl
for a in plain anchor main main anchor plain; do sh jit tcp.php "$a" 32 http auto mixed;done >data/load.jsonl
