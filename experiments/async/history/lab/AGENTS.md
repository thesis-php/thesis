# PHP 8.6 runtime experiments

This directory contains a lab for revision 28e917d0. Keep the baseline and the test suite unchanged.
Use prepare.sh to copy the saved source files into isolated trees. Keep raw samples separate between runs.

- A queue of integer tickets still needs a strong owner for each waiting worker. Remove that entry in finally.
  Test a forced interruption followed immediately by a second wait before the earlier queue entry runs.
- A synchronous root can own an external child table until async returns. Restore direct ownership on exceptional
  exit. A detached tree or an unowned wait can become unreachable and must remain collectible.
- Test the cost of the next collection separately from the triggering operation. At 15,000 waiting HTTP clients
  two passes with 46 roots took 35.45 and 2.40 ms on main and next in the locked comparison.
- A transport registry can reconnect isolated tasks. Compare runtime, timed and next with the same HTTP handler.
  Include cold admission, one active peer, all peers, new peers, mixed pipeline traffic and teardown.
- Keep the pooled Fiber control. Allocating a new Fiber for each short job conceals scheduling overhead.
