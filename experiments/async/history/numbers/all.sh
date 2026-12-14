set -eu
sh container.sh sh -ec '
    sh check.sh
    sh lifetime.sh
    sh cpu.sh
    sh net.sh
    sh load.sh
    sh extra.sh
    sh paired.sh
    sh packed.sh
    sh confirm.sh
'
