# thesis/async-x

## Invariants that must not be broken

- The public API consists of the functions in `src/api.php` and `Task`. Runtime types live in `Internal`.
- A zero-delay timer scheduled by a timer callback runs on a later loop iteration.
- A suspended task keeps its worker. When the task finishes, the worker returns to the LIFO pool
  if there is room, or exits if the pool is full. The limit applies only to idle workers.

## Decisions

- Keep the experimental runtime independent of `thesis/async` so both packages can run in one process.
