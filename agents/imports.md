# Moving an older repository into the monorepo

Read before moving a package of an older `thesis-php/<name>` repository into `packages/<name>/`.
`kafka` is the reference: it came from a repository on amphp and was rewritten on the task tree.
What a package holds is in `manifests.md`, its repository in `repositories.md`, its series in `versions.md`,
its changelog in `changelogs.md`.

## Rules

### Before the move

- Read the old repository first: its README, its instructions for agents, its notes of decisions and open tasks.
  Write down what was right and what we reject, with the reason.
- Decide with the user what changes the whole port, before any code: how far the public API is rewritten,
  which external dependencies stay, where the services of its tests run.
- Run `git ls-remote --heads --tags` on the old repository and choose the series above every tag and every
  branch named like a series (`versions.md`): a branch `0.1.x` there makes `0.2` the first series here.
- Decide whether the package continues the older one or is written anew: its changelog follows from that
  (`changelogs.md`).

### What is copied

- Files are copied, history is not: a shallow clone into a scratch directory, then `src/`, `tests/` and what
  the package needs to build its sources (a code generator with its schemas goes to `codegen/`, runnable
  examples to `examples/`). The old history stays in the old repository, which becomes the split repository.
- Not copied: the CI workflows, the `Makefile`, the configs of the quality tools, `composer.json`, the files
  of an agent tool (`.claude/`, `CLAUDE.md`), `.gitattributes`, the license. The monorepo generates or already
  has each of them.
- The knowledge of the old repository is rewritten, not copied. Invariants and rejected approaches go to
  `packages/<name>/AGENTS.md`, in its two sections. Open tasks and plans go to `ideas/<name>.md`.
  Rules of the old instructions that a topic of `agents/` already states are dropped.
- The services of its integration tests go to the root `compose.yaml` without published ports: the tests run
  in the `php` container. `make test` starts every service, and a test fails without its service.

### The package

- Write `package.php` after an existing package and run `make sync`. A dependency that the monorepo replaced
  is removed (`ideas/roadmap.md` lists them): amphp and Revolt by `async`, `io` and `net`, the older Thesis
  packages by the ones that absorbed them, `package-version` by `Composer\InstalledVersions`
  with `composer-runtime-api` in `require`.
- A namespace outside `src/` and `tests/` (a code generator) is a dev autoload of the root `monorepo.php`.
- Functions leave class files for `api.php` or `Internal/internal.php` (`manifests.md`): Composer loads
  a class file only when the class is used, so its functions would be undefined.
- Renaming or deleting a file of functions after a `make sync` breaks `vendor/autoload.php`: it still lists
  the old path, and `make sync` itself needs the autoload. Fix the path in the `autoload.files` of the root
  and the package `composer.json` by hand, run `composer dump-autoload` in the `php` container, then `make sync`.
- An exception of the old tool configs (`ignoreErrors` of PHPStan, a skip of the fixer) does not move
  to a root config: the code is fixed, or the manifest declares the skip (`manifests.md`).
- A package whose tests need a service has `mutationTesting: false` with the reason, until `make infect`
  starts services.

### The rewrite on the task tree

- Rewrite from the bottom: the codec, the connection, what routes requests, then the public clients.
  Check each layer against the real service before the next one, with a script in `var/` if the tests
  are not ported yet.
- A long-lived client follows `services.md`: construction without I/O, `start($group)`, background work
  as daemons of that group, `stop()`.
- A cancellation token of amphp has no counterpart. A parameter that took one is removed, and the caller
  bounds the call with `timeout()`. What a token stopped inside is a cancelled daemon or a `Deferred`
  that the waiting callers get failed. Shared lazy work is an `Async\Once`.
- An `Amp\Future` of a call whose result comes later (a record that the producer sends on its own) becomes
  an `Async\Awaitable`: the package keeps a `Deferred`, returns it as `Awaitable` and completes it (kafka:
  `Producer::produce()`), plus a blocking method for a caller that only waits (`produceSync()`).
  A task of a group is not such a result: its unawaited failure cancels the group, and it costs a fiber per result.
  Any other `Amp\Future` becomes a blocking call, and a caller that wants concurrency starts a task.
- A detached `async()` or `EventLoop::queue()` becomes a daemon of the client's group that catches its own
  failures: an unhandled failure of a child cancels the whole group.
- Durations become `Time\Duration` in the API and `int` nanoseconds of the loop clock inside (`php-api.md`).
- Port the tests after the code they cover, and keep their scenarios: they are the specification of the port.
- Several agents may rewrite disjoint directories at once. Each runs the tools only on its own paths
  (`make phpstan P=<name>/src/<Dir>`). Only one session runs `make sync` or a tool on the whole package.

### After the move

- Update `ideas/roadmap.md`: the package is no longer a plan.
- The old repository is taken over by hand (`repositories.md`): until then `bin/monorepo github` refuses it
  and CI fails. Its series branches stay as they are.
- The first changelog entry says where the package moved and what it is written on.

## Decisions

- Rejected: importing the history (`git subtree add`, `git filter-repo`): `repositories.md` has the reasons.
- Rejected: a mechanical port that keeps the amphp-shaped API (a `Cancellation` parameter replaced by a look-alike,
  a `Future` by a task handle). It contradicts `services.md`, a task handle cannot outlive its group,
  and the API would be rewritten again later.
- Rejected: copying the old journal of tasks into the package. Finished tasks are in the code and in the old
  history, the reasons that still matter are invariants, and open tasks are plans, which live in `ideas/`.
