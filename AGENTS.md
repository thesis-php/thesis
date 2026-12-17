# Thesis

Thesis builds asynchronous PHP packages on the thesis/async event loop using PHP 8.6's `Io\Poll`.
Rework ideas from amphp and older Thesis packages independently, without depending on them.
Thesis runs on Unix. Packages that need 64-bit PHP declare it.

Write packages, tools and project scripts in PHP. Use JavaScript only for frontend code and its build
and development tools. Do not introduce Python code or require Python for project commands.

Prefer preserving the public API. Unless the user requested the specific API change, explain the trade-off
and get approval first. This includes unreleased packages and `@internal` members of public types.

Until `thesis/async` 1.0, any package can break compatibility to improve the design. Update callers
directly without shims. Keep an unreleased package's version. A break in a released 0.x package starts
the next minor. From `thesis/async` 1.0, breaking its API requires a major release.

## Where to start

- Find packages and their direct runtime dependencies in the [catalog](agents/packages.md).
  Each `packages/<name>/` ships as `thesis/<name>` through a read-only repository. Only `package.php`
  declares its description and dependencies. The root config is `monorepo.php`.
  Derive package lists from manifests. Never maintain them by hand in shared files.
- Before editing or reviewing a package or tool, read its full `AGENTS.md` on disk if present,
  then its relevant topics. Startup instructions can be truncated.
- Before changing or documenting public behaviour, check the package README's guarantees.
  Before first using a package in a session, consult its README or skill for the API you need.
  Search README headings or symbols first. Read only the relevant section up to the next heading of
  the same or higher level. If the API is missing, check the declaration, PHPDoc and tests.
- For package READMEs follow [package-docs](skills/package-docs/SKILL.md). Before any site build,
  preview or site edit, read [docs/AGENTS.md](docs/AGENTS.md). Builds and previews need a separate
  worktree to protect the developer's running server, even on another port.

## Topics

Read [PHP code](agents/php.md) in full before writing, editing or reviewing PHP in a package or tool.
Read each applicable topic before the work it covers.

- [Objects](agents/php-objects.md) for class design, properties, method visibility and order, construction and state.
- [API](agents/php-api.md) for symbols in `src/`, signatures, namespaces, PHPDoc contracts, durations and updating callers.
- [Warnings](agents/errors.md) for PHP calls that can warn, including files, streams, sockets and processes.
- [Exceptions](agents/exceptions.md) for throwing, translating or catching errors, cancellation and failure contracts.
- [Fibers](agents/fibers.md) for per-fiber state, callback order, ownership across waits and cycle collection.
- [Services](agents/services.md) for background work, startup, shutdown, reader loops and reconnects.
- [Platform](agents/platform.md) for OS and integer size assumptions.
- [Tests](agents/tests.md) for writing or changing tests.
- [Mutation testing](agents/mutations.md) for Infection and `make infect`.
- [Coverage](agents/coverage.md) for coverage, mutation workflows and badges.
- [Benchmarks](agents/benchmarks.md) for Tally and changes justified by benchmarks.
- [Package layout](agents/package-layout.md) for new packages, autoloading and files of functions or constants.
- [Manifests](agents/manifests.md) for new packages, dependencies, generated files, manifests and `monorepo.php`.
  When adding or removing features, review [descriptions and keywords](agents/manifests.md#descriptions-and-keywords).
- [Changelogs](agents/changelogs.md) for public API or observable changes (check `[Unreleased]`) and changelog edits.
- [Imports](agents/imports.md) for moving an older Thesis package into the monorepo.
- [Versions](agents/versions.md) for package series and constraints on monorepo packages.
- [Repositories](agents/repositories.md) for splits and package repository settings on GitHub.
- [Releases](agents/releases.md) for release commits, checks and maintenance patches.
- [Publishing](agents/publishing.md) for CI release jobs, tags, GitHub Releases and retries.
- [Agent instructions](agents/instructions.md) before editing `AGENTS.md`, topics or skills.

## Where knowledge lives

- Record important invariants, decisions, traps and rejected approaches with their reasons in the same change.
  Use the narrowest package or tool instructions, or a shared topic for cross-package rules.
  Keep this file unchanged unless the user asks or a shared topic needs a link. Parallel sessions edit it.
- `ideas/` holds plans. Remove completed parts, delete empty drafts and update their links in the same change.
- For workarounds an external change could simplify, propose an `upstream` issue in `thesis-php/thesis`.
  Check for duplicates before filing. Link the external issue or PR if available, explain what to verify
  and change, and keep the reason beside the rule. Use [check-upstream](skills/check-upstream/SKILL.md)
  only when asked to check outstanding issues.
- Follow [review](skills/review/SKILL.md) for reviews and when acting on findings.
  Use [test-instructions](skills/test-instructions/SKILL.md) to check how agents follow a rule.
  Read project skills from `skills/` in this checkout. Installed copies can lag behind.

## Commands

Run project tools in Docker through `make`. Use installed skills for tool details.
Tool configs live in the root, dev dependencies in `vendor/`. See [monorepo](tools/monorepo/AGENTS.md)
for `bin/monorepo` and [PHP CS Fixer](tools/php-cs-fixer/AGENTS.md) for custom rules.

- Run only relevant checks, including at the end. For prose, review the diff.
  Run `make phpstan P=<name>` for PHPDoc changes in a package.
  Verify a clean rebase or fast-forward with Git alone. After conflicts check only the resolutions.
  Leave full runs to CI or the user's pre-push run. Run full `make check` only on explicit request.
- Use `P=<name>` per changed package. Examples include `make phpstan P=async`, `make fixer P=async`
  and `make rector P=async`. For packages with `tests/`, run `make test P=async`. It starts services
  from `compose.yaml` (RabbitMQ, Kafka) via `make up`. Use `make down` to stop them. Never skip an integration
  test for a missing service. A skip hides a broken environment.
- For packages with tests, `make check P=async` runs style, Rector, PHPStan and tests plus the fast monorepo
  `deps-analyze`. CI also checks generated files, compatibility, coverage and benchmarks.
  The monorepo runs PHP 8.6. CI tests each supported older minor separately (`PHP_VERSION=8.2 make test-alone P=time`).
- Run `make sync` after changing a manifest or `monorepo.php`. Never hand-edit generated files.
  When asked to commit, include generated changes with their sources.
- For benchmarks, load tests and one-off timings, read the [server instructions](tools/bench/AGENTS.md)
  and check access with `make -f tools/bench/Makefile check`. Use the dedicated Linux server by default.
  Less background activity makes timings more repeatable. Measure locally if requested, if the server
  is unavailable or if the experiment needs the local environment. Report where and why if local.

## Git

- Work on the current worktree branch. Commit only when asked, with a short imperative subject
  like the existing history. No trailers in commits or PR descriptions.
- Sync with local `main` only when asked. Follow [sync-worktree](skills/sync-worktree/SKILL.md).
  Keep history linear with fast-forward, rebase or squash. Never create merge commits.
  Undo a pushed commit with `git revert`, never by rewriting history.
- The user pushes `main` and maintenance branches (`<package>/X.Y.x`). CI publishes package releases.
  When asked to publish component documentation, use [release-docs](skills/release-docs/SKILL.md)
  to push its documentation tag to the monorepo.
- Keep an empty directory with an empty `.gitignore`, never `.gitkeep`. Remove it when the directory gains files.
