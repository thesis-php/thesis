set -eu
sh container.sh sh -ec '
    sh screen.sh
    sh check.sh >data/check.log
    sh cpu.sh
    sh more.sh
    sh plain.sh >data/plain.log
    sh shape.sh
    sh repeat.sh
'
