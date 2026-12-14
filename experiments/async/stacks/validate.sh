set -eu
mkdir -p validate/main/packages/async validate/main/vendor
cp -R main/packages/async/src validate/main/packages/async/
cp prepare.sh validate/
cp -R patches validate/
(cd validate && sh prepare.sh plain owned wake anchor stock viewed tracked solo lanes compactprobe)
for a in plain owned wake anchor stock viewed tracked solo lanes compactprobe; do
    diff -qr "$a/packages/async/src" "validate/$a/packages/async/src"
    diff -qr main/packages/async/tests "$a/packages/async/tests"
done
for a in anchor solo; do
    cp -R validate/main "validate/$a-full"
    patch -s -d "validate/$a-full" -p1 <"$a.diff"
    diff -qr "$a/packages/async/src" "validate/$a-full/packages/async/src"
done
