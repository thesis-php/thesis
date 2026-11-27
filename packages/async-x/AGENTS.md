# thesis/async-x

## Invariants that must not be broken

- The public API consists of the functions in `src/api.php` and `Task`. Runtime types live in `Internal`.
- A zero-delay timer scheduled by a timer callback runs on a later loop iteration.
- A worker returns to the idle pool after its task body finishes. A suspended task keeps its worker.
  Wakeups resume that worker directly.

## Decisions

- Keep the experimental runtime independent of `thesis/async` so both packages can run in one process.
