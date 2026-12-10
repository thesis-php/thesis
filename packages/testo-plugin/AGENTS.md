# thesis/testo-plugin

These Testo plugins support tests for Thesis packages and applications that use them.

## Invariants that must not be broken

- Testo collects per-test coverage inside the test pipeline. Exercise the interceptors from a test body as well:
  Infection otherwise misses setup and teardown around the test, including seed selection and failure reporting.
- Virtual time wraps the test and its hooks inside Testo's per-test guards, once per data set.
  Keep virtual time in the caller. Wrapping it in an extra task changes root task IDs and adds parent waits
  to the traces observed by a top-level test.
- Scheduling is independent of the clock. The schedule interceptor wraps Testo's expectations so it sees
  the final status, inside the per-data-set message scope so the failure carries its seed.
  Every randomized test gets its own seed unless `THESIS_SEED` is set. Replay with
  `THESIS_SEED=<seed> make test P=<name> ARGS=--filter=<test>`.
- `PhpErrorsPlugin` throws from its own handler, set around the run of the test, not through `exceptionally()`:
  the levels of `exceptionally()` do not reach a fiber started inside it, and the tasks of a test are such fibers.
  It respects `error_reporting()` (`@`), which PHP keeps per fiber. The monorepo applies it to every suite
  through `plugins` of the root `testo.php`, so `PhpErrorsTest` relies on it being there.
- A class and method both marked with `#[RandomizeSchedule]` share one schedule. FIFO tests bypass seed selection.
  Tests share the process event loop and own cleanup of their pending work.
  Measure virtual elapsed time from the loop reading at entry.

## Decisions

- Tests that need a task group call `async()` explicitly. Rejected: wrapping the test by attribute or by its
  parameter type. No application test needed the wrapper, and it complicated child failure handling in Testo.

- One package for all Testo integration of thesis: a plugin for another package goes here too. Rejected:
  the plugin in `tests/` of thesis/async (users could not install it), in `src/` of thesis/async (every user
  of async would depend on Testo).
- Named `testo-plugin`: the tool, then its own word for an extension, so the name says what the package is
  and still fits once it grows. Rejected: `testo` (reads as Testo itself or its fork), a feature name like
  `testo-virtual-time` (outgrown by the next plugin), `testo-bridge` (a bridge of Testo brings a library
  into Testo, the other way round).
- Rejected: `PhpErrorsPlugin` replaced by `ErrorHandlerPlugin(failOnError: true)` of testo/error-handler.
  It fails the test after it ends, so the test runs on past the warning and fails on its consequence.
  Keep this workaround internal. Replace it when the supported testo/error-handler release can throw at the
  error site and passes the suppression and child-task tests (php-testo/testo#438).
  Testo registers it in every suite by default, inner to ours (`ORDER_CLOSE_TO_TEST`): it forwards an error
  to our handler first, ours throws, and nothing is left for it to capture.
