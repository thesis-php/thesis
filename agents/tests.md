# Tests

Run `make test P=<name>` for a package or tool with `tests/`. Pass options in `ARGS`.
For packages with `mutationTesting` (on by default), follow [mutation testing](mutations.md).
See [coverage](coverage.md) for CI and badges.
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

## Decisions

- Rejected: moving `var/phpstan`, `var/rector` and `var/php-cs-fixer.cache` to `/tmp`. Every container
  would start cold. Parallel runs can overwrite a cache without deleting another run's working files.
- Rejected: `TextLog` from thesis/async-trace for tests built on async. It suits scope trees, cancellation
  and waits. Package tests check values, bytes and frames. Real timestamps vary across runs in io, net
  and most of amqp. Even on virtual time, tracing internal scopes and waits such as
  `KeyedMutex::synchronized()` in `Cache\Local` makes refactoring break tests. The `#[RandomizeSchedule]`
  seed reorders lines within a tick. A log line is no shorter than `now()->sub($start)`.
