# Benchmark server

Use this dedicated Linux host for benchmarks, load tests and timing experiments. Run local commands
from the repository root. OpenSSH reads the address and host key from this checkout.
No personal SSH alias is needed. Check access before copying files.

```sh
make -f tools/bench/Makefile check
ssh -F tools/bench/ssh_config bench
```

Each operator keeps a private key in ~/.ssh/thesis-bench or ~/.ssh/id_ed25519.
For another path add `-i /path/to/key`. Load passphrase-protected keys into ssh-agent first.
If access fails, check the selected key with the operator. Never disable host key verification.

## Run local code without a push

Create a fresh directory per run. Transfer only the inputs you need, including uncommitted files.
For example, from the repository root with a standalone script at var/probe.php, run

```sh
run=$(ssh -F tools/bench/ssh_config bench 'mktemp -d /var/tmp/thesis-bench.XXXXXXXX') &&
rsync -a -e 'ssh -F tools/bench/ssh_config' docker/php var/probe.php "bench:$run/" &&
ssh -F tools/bench/ssh_config bench "cd '$run' && flock -w 600 /run/lock/thesis-bench.lock sh -e" <<'SH'
image=$(docker build -q php)
echo "$image"
docker run --rm --network none -v "$PWD:/work:ro" -w /work "$image" php probe.php
SH
```

Use the image required by the experiment. Build or pull it before measurements. Record the image ID or digest,
commit, local changes and command with the results. For writable output, mount a separate
directory under `$run` at /results. Copy it back with
`rsync -a -e 'ssh -F tools/bench/ssh_config' "bench:$run/results/" "var/${run##*/}/"`.
Check the local files before removing only the temporary directory you created.

Hold /run/lock/thesis-bench.lock across a series, including setup that puts load on the host.
If the lock is busy, wait. Never stop another run or prune shared Docker data.
Keep the host's CPU, network and service settings unchanged unless the operator asks.

For CPU placement, check `/sys/fs/cgroup/cpuset.cpus.effective` inside each container.
`lscpu` lists online CPUs even when a separate partition owns some of them. If the host has
an isolated `lab.slice`, check its availability and CPU set before planning a run. A container
started with `--cgroup-parent=lab.slice` can use that partition. A load generator in a separate
default container can use other cores. A single container's `taskset` cannot span both partitions.

Do not upload .git, credentials or unrelated changes.

## Grant and revoke access

Every installed key grants root on this host. Only an operator can approve changes.
Use one public key per machine in authorized_keys with an owner and machine comment.
Verify the fingerprint with its owner. Never commit private keys or passwords.
Review the list before installation. Git changes alone do not change live access.

```sh
ssh-keygen -lf tools/bench/authorized_keys
ssh -F tools/bench/ssh_config bench 'ssh-keygen -lf /root/.ssh/authorized_keys'
```

To add one approved key, pipe only its new line to the server. Replace OWNER@MACHINE
with its exact comment. Keep the current session open until the new login works.

```sh
awk '$3 == "OWNER@MACHINE"' tools/bench/authorized_keys |
  ssh -F tools/bench/ssh_config bench 'umask 077 && cat >> /root/.ssh/authorized_keys'
```

To revoke access, remove that key from /root/.ssh/authorized_keys and the repository.
Check the fingerprints again. Existing sessions stay open until disconnected.

## Recreate the server

1. Set HostName in ssh_config. From the provider console read
   `cat /etc/ssh/ssh_host_ed25519_key.pub`. Replace the line in known_hosts with
   `bench ssh-ed25519 BASE64` using that public key. Verify the fingerprint at the console.
2. On a fresh host, install the reviewed keys once with the command below. It preserves
   any provider keys. Enter the initial root password at the SSH prompt only.
3. Check key login and compare fingerprints. From the repository root run
   `make -f tools/bench/Makefile provision` once on a fresh Ubuntu 24.04 host.
   It takes the shared lock, installs Docker, Compose and the command-line tools,
   enables Docker and runs the read-only check. It leaves keys and CPU policy alone.
   Restore any experiment-specific setup separately.

```sh
ssh -F tools/bench/ssh_config -o BatchMode=no bench \
  'umask 077 && mkdir -p /root/.ssh && cat >> /root/.ssh/authorized_keys' < tools/bench/authorized_keys
```
