# Coverage and CI

See [mutation testing](mutations.md) for local Infection runs, surviving mutants and ignores.

## Workflows

- [Mutation tests](../.github/workflows/mutations.yaml) runs full suites for packages with `requireFullMsi`.
  PRs and pushes to `main` or maintenance branches select changes to `src/`, `tests/` or `package.php`.
  Changes to `infection.json5` or the workflow run all eligible packages, as does a missing base commit.
  Nightly runs on `main` cover dependency and tooling changes. Manual runs take one package or all by default.
  Survivors appear in the log and fail the workflow. GitHub Actions sends notifications.
  CI and releases run independently.
- Run `make coverage P=<name>` per package. All suites together exhaust 2 GB in Xdebug. Individual runs
  took at most a minute. Only integration suites start services so broker failures stay local to those suites.
  For required MSI, Testo also writes coverage XML and JUnit. After it passes, Infection reuses both
  with `--skip-initial-tests`. The [CI coverage job](../.github/workflows/ci.yaml) covers the rest.
- Both jobs run on `ubuntu-24.04-arm`, where coverage was tested. On x86_64, Xdebug 3.6.0alpha1 with
  PHP 8.6.0 crashed with signal 11 on the first test of every Infection baseline. Reproduce under
  `docker run --platform linux/amd64` with
  `XDEBUG_MODE=coverage vendor/bin/testo run --coverage --coverage-xml=/tmp/cov --suite=formatter`.
  Removing `--coverage-xml` disables per-test coverage and passes at any `--coverage-level`.
  ARM64 passed on a Mac. Move `infect` back to `ubuntu-latest` once an Xdebug release passes there.
- [Package badges](../tools/monorepo/agents/generation.md#readmes-and-badges) use Stryker Dashboard and Codecov.
  Upload failures never block releases.

## Stryker Dashboard

On `main` after a successful baseline, `infect` publishes `.stats.msi` from `var/infection/<name>.json`
to module `<name>` of `github.com/thesis-php/thesis`, even if mutants survived. This keeps the score current.
Set the monorepo secret `STRYKER_DASHBOARD_API_KEY` to the repository key from dashboard.stryker-mutator.io.
Infection builds the full mutant report only during its own upload.

## Codecov

- Coverage has no target, statuses or PR comments. Each suite uploads Clover with its package flag.
  Codecov carries each flag forward until its next upload. Reports include every package's source,
  so [each component](../.github/codecov.yaml) pairs the flag with `packages/<name>/src/**` to count
  only the package's own tests.
- Set the monorepo secret `CODECOV_TOKEN` or disable token requirements for public repositories in the
  organization's Codecov settings. Check that Codecov's default branch is `main` (it can start as `master`).
  Only default-branch uploads save the component config used by badges. Otherwise a badge can show
  `unknown` even when the API reports coverage.

## Decisions

- Rejected: Infection's `logs.stryker`. In 0.35.12 it omitted `?module=`, so matrix jobs would overwrite
  each other's score for the same project and branch. The `make` container also lacks the CI environment
  it reads for the branch and key.
