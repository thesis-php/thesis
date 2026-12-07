RUN = docker compose run --rm --no-deps node npm

build:
	$(RUN) ci
	$(RUN) run build
.PHONY: build

test: build
	$(RUN) run check
	$(RUN) test
	docker compose run --rm --no-deps browser node --test tests/browser.test.mjs
.PHONY: test
