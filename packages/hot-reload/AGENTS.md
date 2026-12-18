# Hot reload

## Invariants that must not be broken

- The CLI selects `Watcher\Files` for watched paths. Without paths it uses `Watcher\None`, which starts no task.
- The signal subscription and file watcher belong to the dev session. Take the first snapshot before starting
  the worker. Child exit reporting has its own task so a failed launch leaves reload requests active.
- File changes and SIGHUP post to the same one-slot channel. After the old worker exits, drain the pending
  request and refresh the shared snapshot without suspending before launching its replacement. This includes
  saves during shutdown that polling has yet to see. Changes after that snapshot can request another reload.
- The watcher waits for the configured duration after the most recent detected edit on the async monotonic clock.
  Scan again at the deadline so an edit before the next regular poll resets the wait. SIGHUP requests a reload immediately.
  Refreshing the snapshot for a launch clears pending edits already covered by that launch.
- The CLI traps SIGHUP, SIGINT, SIGQUIT and SIGTERM until the supervisor group has joined. Restoring the default signal
  actions while the worker is stopping can kill the supervisor before it reaps the worker.
  A stop signal closes the reload channel. The supervisor finishes in its group while the worker and file watcher
  are still owned by that group.
  Start a replacement only after the worker exits.
- Keep the worker in the inherited process group. A terminal interrupt already reaches both processes.
  A second signal can kill the worker during cleanup. Check for a controlling terminal through /dev/tty
  even when stdio is redirected. Scripts stop the supervisor with SIGTERM.

- Exercise the supervisor in the test process with real child workers so Infection can mutate it.
  The CLI tests run separately to check terminal and signal handling.
- Test workers block the expected signal before announcing readiness and wait with `pcntl_sigtimedwait()`.
  If the signal arrives just before `sleep()`, PHP can defer the handler until after the supervisor kills the worker.

## Decisions

- Rejected: polling file paths and `mtime` alone. An atomic replacement with the same timestamp changed the
  code without changing that snapshot. The watcher compares paths and hashes of file contents.
