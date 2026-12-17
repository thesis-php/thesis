# Splitting package histories

`make split` (`Internal\Split`) splits each `packages/<name>` at `refs/heads/main`.
With `SPLIT_REMOTE` (`https://x-access-token:<token>@github.com/thesis-php`) it pushes the
[eligible repositories](github.md#repository-identity) to `main` of `thesis-php/<name>` in parallel.
Leave `SPLIT_REMOTE` unset locally to print the commits without pushing. CI (`.github/workflows/ci.yaml`)
runs the command after `github` on each push to `main`. Only [this branch](../../../agents/versions.md)
gets split into branches. The [release](release.md) pushes version tags.

## Package contents

- `packages/<name>/.split` (`Monorepo::SPLIT`) lists the package entries to keep in the
  [split repository](../../../agents/repositories.md). This allowlist keeps new top-level monorepo files
  out of the split and every install by default.
- `sync` rejects missing or nested `dist` paths. The split keeps whole top-level entries, so a nested path
  would match nothing. Include `src/` in Composer mappings, Testo paths and the split only if the directory exists.
  Declare Composer executables in `Manifest::$bin`. `sync` checks that each path names a file in the package
  and includes its top-level entry in the split.
- Rejected: an exclusion list. A forgotten file leaks into every install.
- Rejected: `.gitattributes` with `export-ignore` on a full copy of the package.
  Only the archive shrank. The repository, source installs
  and Packagist's `dev-main` still included tests and monorepo files. Changes to those files alone
  produced split commits.
- Read `.split` from the commit it filters. Keep entries of `packages/<name>` by name, one per line.
  A line matching no entry, including the header, keeps nothing. This avoids special syntax.
  Without the file, split the whole package. Commits before these lists already have published IDs.
  Applying the head's list to the whole history would change old trees and all their IDs every time
  the list changes. A changed list produces an ordinary commit adding or removing an entry.
- Rejected for the list:
  - Running `package.php` from the commit. As with [releases](release.md#decisions), the head's classes
    cannot safely run old PHP code. The list also depends on the rules in that commit's `Generator`.
  - Appending commits incrementally. This requires fetching split state and prevents the release
    from computing a tag's commit from the monorepo alone.
  - Moving shipped files into a subdirectory (an extra level in every class path) or making `src/`
    the split root (puts `composer.json`, `README.md` and the `time` polyfill in the PSR-4 root).
  - Installing josh or git-filter-repo just to filter a single tree.

## Invariants

- A split must be deterministic. The same monorepo commit produces the same package commit on any machine.
  Never force a push. The headers copied, parents retained, their order and the entries of the tree
  all determine published commit IDs. Changing these rules rewrites every split repository.
  `givesTheSameIdsForEveryKindOfCommit` pins the IDs checked against a model built with `git commit-tree`.
  `givesTheSameIdsForLinearHistory` pins a history for which splitsh-lite gave the same IDs, so switching
  from that tool needed no force push.
- Resolve `main` once (`show-ref --verify`, then `rev-parse`). Ignore the working tree and current branch.
  Only Git objects determine the split. Run Git without the caller's `GIT_*` variables, replace refs
  or grafts (`Git::ENV`).
- Throw on a split failure before any push. Never rely on `assert`. With assertions disabled, an empty
  commit ID would produce the refspec `:<ref>`, deleting the split branch. The app bypasses the rulesets.
- Check that parents are split before their children. While `--topo-order` holds, no test can trigger
  this check. It turns a broken order into an error before the split can create a new root.

## Decisions

- Rejected: `git subtree split` walks the whole history on every run. Actions that copy files to a new
  commit lose history and deterministic IDs, so every split creates a commit.
- Rejected: splitsh-lite. Its git2go v34 needs exactly libgit2 1.5, absent on GitHub runners and in our
  PHP image. Building it on each push took 53 of the job's 79 seconds. `bin/monorepo split` reproduced
  the old commit IDs, preserving history. A fork with a prebuilt image would still pin cgo to libgit2 1.5
  and need an image to publish. A Go tool adds a toolchain for a few Git commands and a loop.
  Caching the splitsh image keeps the unmaintained binding.
- Our implementation runs one `git rev-list --topo-order` and one `git cat-file --batch` for all packages,
  computes IDs with PHP's `sha1()` and writes commits directly as loose objects. Avoid caching.
  Splitsh keyed its cache by ref name, so moving a ref back returned the old split.
- Keep only the frontier of the walk in memory. Drop the heads of a commit after its last child.
  Heads per package and commit exhausted memory on long histories. `keepsMemoryOfHeadsFlatAsHistoryGrows`
  guards against this. `SplitCommit` names parents by ID because PHP crashed freeing a chain of about
  60 000 objects holding their parents. The ID type guards this case. A 60 000-commit test would spend
  half a minute in `fast-import`.
- When a commit lacks a package, pass its parents' split heads to its children. Re-adding a removed
  package continues its history. Splitsh started a new root that required a force push.
  Treat a file or link at `packages` as a commit with no packages so later splits still work.
- Follow the directory name. Renaming starts a history or resumes a previous directory's history under
  that name. When we renamed Testo's GitHub repository, the next push could no longer fast-forward.
  For an unreleased package, let `github` create a repository and `packagist` register the new name
  after the first push. Retire the old repository and Packagist entry separately.
- Drop a parent that is an ancestor of another parent and keep repeated parents once. Keep a merge
  only where both sides changed the package. Reuse the sole parent when the trees match.
- Copy author, committer, encoding and message byte for byte. Drop every other header.
  Signatures (`gpgsig`, `mergetag`) belong to the monorepo commit.
- Write the split tree as a loose object too. Preserve package entries byte for byte, including modes
  such as `40000` or `040000`. `keepsOnlyEntriesThatListOfPackageNames` checks that Git writes the same
  object for the same files. Build the tree once per package change and keep only the latest entry
  for each package to bound memory as history grows.
- Reuse an earlier run's loose object only if it inflates to exactly the same object. A run killed
  during a write leaves a broken object.
- Pass `SPLIT_REMOTE` credentials in the environment of `git push` as `url.<with>.insteadOf <without>`
  (`Remote`). Process arguments are visible to everyone in `ps`.
