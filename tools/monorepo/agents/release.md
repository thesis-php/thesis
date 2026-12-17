# Package releases and documentation tags

`make release` (`Internal\Release`, `ReleaseCommand`) publishes
[eligible changelog headings](../../../agents/releases.md#eligible-headings) at `COMMIT` (default `HEAD`)
and completes [partial releases](../../../agents/publishing.md#ci-and-retries).
CI runs the `release` job in `.github/workflows/ci.yaml`.
Without `SPLIT_REMOTE`, the command reads the public repositories and only prints the plan.
Both modes need `GITHUB_TOKEN` for `Repositories::isSplit()` and GitHub Releases.
Preview with `GITHUB_TOKEN=$(gh auth token) COMMIT=origin/main make release`.

## Invariants

- `ReleaseCommand` checks that the commit is reachable from the selected monorepo branch.
  Build the plan from three sources.
  - Read changelogs and generated `composer.json` files from the selected commit's Git objects.
    Ignore the working tree. Never execute the commit's PHP.
  - Read split tags with `git ls-remote` for packages with a heading. Fetch nothing.
  - Check the [split's identity](github.md#repository-identity) with `Repositories::isSplit()` and existing
    GitHub Releases with `GET releases/tags/<tag>` on the split and monorepo (`Publisher::hasGitHubRelease()`).

  A new check must fit these inputs. Never base a release on another monorepo commit's contents, an object
  or branch fetched from a split repository, or a monorepo tag.
  See [what the release does not check](../../../agents/releases.md#what-the-release-does-not-check).
- For a new maintenance patch, the previous stable split tag in the series must be an ancestor of the
  package's [locally computed split](split.md). Direct dependencies must already have their changelog
  versions tagged in their split repositories.
- To test that a tag's commit need not be read, clone first and tag a later split that the clone cannot
  compute (`continuesReleaseAtCommitOfItsTagThatIsNotLocal`). The release itself writes splits of ancestors
  into the clone. A tag at such a commit would let code that reads the commit pass the test.
- `Plan::of()` finishes before `Publisher` pushes anything. It returns releases in dependency order or errors.
  Any error prevents publication. Record a `MonorepoException` from GitHub or `composer.json` against
  the current package and continue collecting errors for the others. This loses the remaining reasons
  for that package. Rejected: collecting them around every throwing call. GitHub failures are transient,
  nothing is released and the next run prints the rest.

## Tags and mirrors

- The split tag decides whether a heading has been released. Check and publish an untagged version.
  For an existing `vX.Y.Z`, create only missing GitHub Releases in the split and monorepo. A tag without
  the `v` belongs to an older package of the same name.
- `ReleaseCommand` makes a second pass to mirror each release with one request (`Publisher::mirror()`).
  The monorepo tag `<package>/vX.Y.Z` (`Release::$mirrorTag`) points to `Release::$origin`.
  `Splitter` records the monorepo commit that produced each split commit in `Splits::$origins`.
  This covers the head and tags of ancestors. For a later commit, the origin is `null`. In that case
  `Plan` skips the monorepo query and `mirror()` only reports the missing origin.
- Read the series from `branch-alias` in the generated `composer.json` (`Series::ofComposer()`).
  CI keeps it in sync with the manifest.
- `Refs` reads split versions with composer/semver. It treats `v0.1.4` and `0.1.4` as the same version
  and recognizes older tag formats. `Version` only models what the release writes (`X.Y.Z` with an
  optional `-alphaN`, `-betaN` or `-RCN`).

## Decisions

- Rejected: reading the version from the commit's `package.php`. The head's classes cannot run a manifest
  from another commit, and parsing PHP by hand breaks on the first refactoring.
- Rejected: fetching all split tags into the monorepo. `ls-remote` answers the same questions without
  writing refs that a later run would have to prune.
- Rejected: using history to distinguish our tags from an older package's tags (`merge-base --is-ancestor`
  with the split of every head of `main`, fetched first). A clone has only the splits it computes, and
  each CI checkout layout introduced a different bug. The `v` tells the tags apart.

## release-docs

`bin/monorepo release-docs COMPONENT [vX.Y.Z]` uses local tags for a preview. With `--push`, read tags
from origin's push URL so a local preview can be published under the same name. Keep the preview commit
if the selected source (default `HEAD`) has the same README, docs and assets. Use the maintainer's Git
transport settings and push only that tag. For older source commits without `.github/workflows/docs-tag.yaml`,
the publisher dispatches [Pages](../../../docs/AGENTS.md) on `main`.
