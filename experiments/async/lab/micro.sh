set -eu
for size in 1000 5000 15000; do
    for block in 1 2 3; do
        for arm in fiber main direct slot tree compact both both compact tree slot direct main fiber; do
            sh run micro.php "$arm" "$size"
        done
    done
done
