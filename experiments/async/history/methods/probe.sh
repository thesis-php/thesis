set -eu
for a in main solo detached resume plain; do
    test -d "$a" || continue
    cp -R "$a" "$a-probe"
    path=packages/async/src/Internal/Loop.php
    sed '/$this->tickId = str_increment/i\
                \\Probe::tick();
' "$a/$path" >"$a-probe/$path"
    grep -Fq '\Probe::tick();' "$a-probe/$path"
    touch "$a-probe/vendor"
done
