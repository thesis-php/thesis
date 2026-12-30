# Preparing a package release

Read [versions](versions.md) for series, [changelogs](changelogs.md) for notes and
[publishing](publishing.md) for CI, split tags, GitHub Releases and retries.
See [the release command](../tools/monorepo/agents/release.md) for implementation details.

A release commit turns `[Unreleased]` into version headings in one or more packages.
After checks, a push to `main` that changes a package changelog triggers a release. CI also checks when
the previous tip is missing, including the first push to a maintenance branch.

## Eligible headings

On `main` the release job checks the heading just below `[Unreleased]` in **every** package at the
pushed commit. The [split repository](repositories.md) tag decides what happens.

- An existing `vX.Y.Z` means the package has shipped. Create only missing GitHub Releases in the split
  and monorepo, using the tagged commit and the current changelog notes.
- If the only matching tag lacks `v`, skip the heading. It belongs to an older package of the same
  name, such as `exceptionally` 0.3.0, whose changelog ends there.
- Without a tag, publish the package at the head of this push only when all the checks below pass.

### Checks for a new version

- Use `## [X.Y.Z] - YYYY-MM-DD` with notes. Pre-release suffixes are `-alphaN`, `-betaN` and `-RCN`.
- Leave `[Unreleased]` empty. Move any changes added between writing the heading and publishing it
  under that heading.
- Use the package's series and the next version after its highest tag in that series. Composer treats
  tags with and without `v` alike. Start at `X.Y.0` or its first pre-release. Continue with the next patch,
  its first pre-release, the next pre-release or the stable version of the latest pre-release.
- Empty `[Unreleased]` in every monorepo dependency in `require`. Tests run against dependency heads
  while users install tags. Release a fix across packages together.
- Verify the split's name and rulesets (`Repositories::isSplit()`). A tag pushed to an older package
  or to a renamed repository cannot be taken back.

Plan everything before pushing. One invalid package blocks the entire release. The job reports errors
across packages so a single correction can unblock them all.

## Maintenance branches

Start `<package>/X.Y.x` at the series' last stable monorepo tag `<package>/vX.Y.Z`. Each push runs the
workflow at its own commit. If the tag predates maintenance support, backport the workflow and release
tooling first. For documentation alone between releases, follow the [site guide](../docs/README.md).

Put the fix and documentation in the package and prepare the next stable patch heading as on `main`.
For a new patch, the local split must descend from the series' last stable split tag. Direct dependencies
must already have their changelog versions tagged in their split repositories.
CI releases only this component, mirrors the tag in the monorepo and refreshes the minor series on Pages.
The split branch stays on `main`.

## What the release does not check

The maintainer preparing the release checks the following, with a reviewer if involved.
Add automatic checks after an actual mistake.
Each new condition multiplies the states of all the others.

- Start a new series above the tags and branches of any older package of that name, following our last series.
- Check for unlisted dependency changes since the tag, stable versions depending on pre-release-only
  packages and lower bounds that no tag meets.
- If publication failed and a later heading started a new series, an older heading can lack a tag.
  Merge its notes into the latest heading.
- Compare the release notes with the tag. Missing releases use the running commit's notes. Existing releases
  never update automatically. Edit both copies on GitHub, in the split and in the monorepo.
- Check [Packagist registration](repositories.md#packagist). The `packagist` command registers a package
  after the first split. Packagist picks up tags made earlier.

## Decisions

- Rejected: releasing only headings added by the push (the first design). Failed checks lost the release,
  a rerun repeated flaky tests and a manual dispatch needed passed checks for that exact commit.
- Rejected: proving every release correct before publication (the second design). It distinguished old
  tags by split history, compared notes with the tagged changelog, shipped files with `.gitattributes`
  and ranges with the previous release, and held back individual packages and their dependents.
  Ten reasonable conditions created new edge cases on every review before the first release and repeated
  Composer's work.
- Rejected: blocking only a broken package and its dependents. Maintainers can fix a changelog in minutes.
  Tracking which packages failed, which were held back and which shipped would complicate retries.
- Rejected: treating an unsupported heading (`0.5.0-rc.1`) as an older package's. The fixed set of older
  headings (`exceptionally` 0.3.0, `formatter` 0.1.0) already parses.
- Rejected: allowing any version above the last tag. A typo like `0.1.14` for `0.1.4` would be permanent.
