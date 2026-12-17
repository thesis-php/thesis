# tools/monorepo

`bin/monorepo` runs Symfony Console commands. Read the relevant topic before changing a command or its tests.

- See [instruction size limits and links](../../agents/instructions.md) for `check-instructions`.
- [Generation](agents/generation.md) covers `sync`, `test-composer`, Composer files, tool configuration,
  package catalogs, README headers, badges, issue forms and CI matrices.
- [GitHub and Packagist](agents/github.md) covers `github`, `packagist`, webhooks, repository checks
  before a push and recovery from partial failures.
- [Splits](agents/split.md) covers `split`, generating and interpreting `.split`, renaming packages,
  writing Git objects, preserving commit IDs and pushing package branches.
- [Releases](agents/release.md) covers `release`, `release-docs`, maintenance patches, package tags,
  GitHub Releases and documentation tags.

## Invariants

- The public format of `packages/*/package.php` and `monorepo.php` is the only `@api`.
  Keep `Manifest`, `Config` and their value objects plain readonly DTOs with named arguments.
  People and agents write these files by hand. Keep implementation details in `Internal\`.
- `Monorepo::load()` reads the manifests, `Generator` builds every derived file and `sync` writes only changes.
  Both generation and release use `Series` for [version ranges and aliases](../../agents/versions.md).
  Only `Series` converts `Manifest::$version` to a range (`^0.Y`, `^X.0`) and an alias (`X.Y.x-dev`).
- Report generation errors before writing anything. Throw `MonorepoException` with one line per problem,
  the path and what to do. CI runs `make sync` and fails on any Git diff. Use `git add --intent-to-add` in
  the CI checkout so the diff includes uncommitted generated files. Exclude Composer's local `.claude/skills` symlink.
- Use [`exceptionally()`](../../agents/errors.md) for files and HTTP. Include the error in `MonorepoException`
  or the command output. `sync` once succeeded without writing a file. Keep `@` for missing files in
  `Monorepo::read()`, checks of loose objects from earlier runs and temporary file cleanup.

## Decisions

- Rejected: a scaffolding command. Copy an existing package by hand.
- Check instruction sizes and links separately from `sync`. A large file or a missing link can hide
  rules even when all generated files are current. Scan the working tree so new topics count before
  `git add` and the check works in Docker when a linked worktree's Git directory is outside the mount.
  Read links from rendered Markdown to resolve reference links and ignore examples in code.
- A separate validator for generated files would create a second source of truth.
  Only failures that prevent generation belong in `sync`. Leave conventions about dependency direction,
  references between packages, namespaces and `AGENTS.md` out of the generator. Add checks when actual
  problems arise. Prefer running Composer or composer-dependency-analyser to duplicating their checks.
  Rejected: layers, a ban on cycles and validating code references against `require`.
