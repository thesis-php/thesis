# Run from the repository root so OpenSSH can find the pinned host key.
SSH := ssh -F tools/bench/ssh_config bench
LOCK := flock -n /run/lock/thesis-bench.lock
PACKAGES := docker.io docker-compose-v2 git make rsync tar util-linux ca-certificates

.PHONY: check provision

check:
	@$(SSH) 'set -e; hostname; uname -rm; id -un; \
		for tool in rsync flock tar git make; do command -v "$$tool"; done; \
		docker version --format "Docker {{.Server.Version}}"; \
		docker compose version; \
		docker info --format "Cgroup driver {{.CgroupDriver}}, version {{.CgroupVersion}}"; \
		lscpu -e=CPU,CORE,SOCKET,NODE,ONLINE'

provision:
	$(SSH) 'set -e; . /etc/os-release; \
		test "$$ID:$$VERSION_ID" = ubuntu:24.04 || { echo "Expected Ubuntu 24.04" >&2; exit 1; }; \
		test "$$(id -u)" = 0; \
		$(LOCK) sh -ec "export DEBIAN_FRONTEND=noninteractive; \
			apt-get -o APT::Update::Error-Mode=any update; \
			apt-get install -y --no-remove $(PACKAGES); \
			systemctl enable --now docker"'
	$(MAKE) -f tools/bench/Makefile check
