# Isolated task experiments

Use main at 28e917d0 with its locked dependencies. Use prepare.sh to copy the saved source files into isolated trees.
Keep the tests unchanged. Store raw results separately for each run.

- Keep callback arity and handle identity for task and daemon. A zero-parameter PHP closure can still use func_get_args.
  Only spawn has no group argument. Cancellation or use of the current task can promote a numeric job.
- An indexed tree needs a synchronous owner. On an interrupted cleanup join, restore local ownership.
  Keep a strong reference to each active worker in the wait path. Exercise a stale wake before the next checkpoint.
- Recheck GC after touching one owner, one new socket, and all peers. An empty method can make the owner a root.
  Keep the graph test for an accidental local copy of TASKS.
- Compare the PHP cost of a new Fiber with a reused worker separately. Recheck unbuffered waits with the
  original weak registrations. The direct variant with a strong first waiter is a control only.
- Count bodies that finish before their descendants. Test ordinary groups and daemons, error identity,
  body release, observers, shield, deadlines and forced interruption before adopting a faster leaf path.
