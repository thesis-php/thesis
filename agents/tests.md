# Tests

Read before writing or changing tests or running `make infect`. Run `make test P=<name>` with options in `ARGS`.
See the [Testo guides](../vendor/testo/testo/skills/) for assertions and CLI options. For the Thesis loop,
see [virtual time](../packages/testo/README.md#virtual-time) and
[randomized scheduling](../packages/testo/README.md#randomized-scheduling).
Read [fibers.md](fibers.md) if callback order matters.

## Writing tests

- Write the failing test first, then the fix.
- A test can wait for I/O at the top level. Use `async()` when the test needs a task group.
- Put helpers in `tests/helpers.php` or a base class. Do not use traits.
- Use `Expect::exception()` if the exception ends the test. To continue, use the package's `thrown()`
  from `tests/helpers.php` and `Assert::instanceOf()`. The helper fails if nothing is thrown.
  Do not repeat `try`, `Assert::fail()` and `catch`.
- To check that a task still waits, pause and call `Assert::false($task->isDone)`. A completion flag
  would need a wrapper closure and a reference.
- If a closure writes a test variable, capture it by reference in every enclosing closure too
  (`static function () use (&$called)`). A single arrow function captures by value, loses the write
  and can make `Assert::false($called)` pass on broken code.

## Files

- Never create test files, directories or Unix sockets in the repository root, even briefly. An interrupted
  test or a mutation can bypass cleanup. For relative paths, change to a temporary directory first
  and restore the working directory in `finally`.
- Use `sys_get_temp_dir()` for files needed only during a run, including sockets and test certificates.
  From the host, `make test` and `make infect` each use `docker compose run --rm`. Docker removes the
  container's private `/tmp` on exit. Clean up in `finally` because runs inside one `make t` share `/tmp`.
- Keep caches, coverage and mutation reports, and benchmark results in `var/`. The checkout lives on the
  host, so later runs can reuse caches and developers and CI can read results after the container exits.

## Mutation testing

- Run `make infect P=<name>` for packages with `mutationTesting` (on by default). Require 100% MSI.
  Add a test for each survivor or simplify redundant code. Once the package reaches 100%,
  set `requireFullMsi: true` in its manifest.
- Ignore a mutant only if no input distinguishes it from the original (often it just runs slower).
  Give the reason above the statement, then add `// @infection-ignore <Mutator>, ...`. This covers
  the whole statement. Inside a loop or `if`, narrow it to the expression where needed, as in
  `/* @infection-ignore LessThan */ $shift < 64`. Infection warns on misspellings and still runs the mutant.
- Check plain functions by hand. Infection has skipped files containing only functions (`src/api.php`,
  `src/Internal/internal.php`) while mutating classes. List mutants with
  `ARGS="--logger-text=var/mutants.txt --log-verbosity=all"`. If a changed function is missing, change a bound,
  flip a sign or drop a statement and verify a test fails. Older runs did mutate functions, hence
  the annotations in `timestamp()` in thesis/time.
- Run packages in parallel only in separate containers. Infection deletes its temporary directory on exit.
  A shared `tmpDir` (formerly `var`) let one run delete another's coverage. Each run uses `--threads=max`.
  Recheck timeouts in isolation because contention can cause a timeout, which counts as a kill.

## CI and badges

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
- [Package badges](../tools/monorepo/AGENTS.md) use Stryker Dashboard and Codecov. Upload failures
  never block releases.

### Stryker Dashboard

On `main` after a successful baseline, `infect` publishes `.stats.msi` from `var/infection/<name>.json`
to module `<name>` of `github.com/thesis-php/thesis`, even if mutants survived. This keeps the score current.
Set the monorepo secret `STRYKER_DASHBOARD_API_KEY` to the repository key from dashboard.stryker-mutator.io.
Infection builds the full mutant report only during its own upload.

### Codecov

- Coverage has no target, statuses or PR comments. Each suite uploads Clover with its package flag.
  Codecov carries each flag forward until its next upload. Reports include every package's source,
  so [each component](../.github/codecov.yaml) pairs the flag with `packages/<name>/src/**` to count
  only the package's own tests.
- Set the monorepo secret `CODECOV_TOKEN` or disable token requirements for public repositories in the
  organization's Codecov settings. Check that Codecov's default branch is `main` (it can start as `master`).
  Only default-branch uploads save the component config used by badges. Otherwise a badge can show
  `unknown` even when the API reports coverage.

## Decisions

- Rejected: manifest skips (`InfectionSkip` generated into `infection.json5`). Infection could skip only
  whole methods or lines matched by text across classes. Detecting stale skips required `sync` to find
  the method and line. Since 0.35.10, annotations name mutators beside the reason and leave with the code.
- Rejected: Infection's `logs.stryker`. In 0.35.12 it omitted `?module=`, so matrix jobs would overwrite
  each other's score for the same project and branch. The `make` container also lacks the CI environment
  it reads for the branch and key.
- Rejected: moving `var/phpstan`, `var/rector` and `var/php-cs-fixer.cache` to `/tmp`. Every container
  would start cold. Parallel runs can overwrite a cache without deleting another run's working files.
- Rejected: `TextLog` from thesis/async-trace for tests built on async. It suits scope trees, cancellation
  and waits. Package tests check values, bytes and frames. Real timestamps vary across runs in io, net
  and most of amqp. Even on virtual time, tracing internal scopes and waits such as
  `KeyedMutex::synchronized()` in `Cache\Local` makes refactoring break tests. The `#[RandomizeSchedule]`
  seed reorders lines within a tick. A log line is no shorter than `now()->sub($start)`.
