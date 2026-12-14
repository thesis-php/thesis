set -eu
TYPES=http POLICIES=forced sh tcp.sh main fast numeric next next numeric fast main > data/http.jsonl
TYPES=http POLICIES=auto sh tcp.sh stock sampled counted probe > data/auto.jsonl
TYPES=echo sh tcp.sh fiber main fast numeric next > data/echo.jsonl
for a in stock sampled counted probe sampled stock; do sh run ramp.php "$a" 4000 http auto; done > data/ramp.jsonl
for a in main kernel fast numeric next; do sh run meter.php "$a" 5000 http auto; done > data/meter.jsonl
