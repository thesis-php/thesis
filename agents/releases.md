# Releases

Read before touching the release (`bin/monorepo release`, `make release`, the job `release` of `ci.yaml`),
split repository tags, their GitHub Releases or the matching monorepo releases.
The versions are in `versions.md`, the changelogs in `changelogs.md`, the code in `tools/monorepo/AGENTS.md`.

## Rules

- **A release is a commit** that turns `[Unreleased]` into version headings (`changelogs.md`), of several packages
  at once. A push that changes a package changelog on `main` releases, after checks, the heading right under
  `[Unreleased]` of every package whose version has no tag in the split repository, as the package is at the head.
  CI also checks for releases when the previous tip is unavailable, including the first push of a maintenance branch.
  Re-run failed jobs to retry a release, or let the next push that changes a package changelog retry it.
- **Maintenance branches.** Start `<package>/X.Y.x` at the last stable monorepo tag `<package>/vX.Y.Z`.
  A push runs the CI workflow at its own commit. For a documentation correction between releases, follow `docs/README.md`.
  When releasing code from a tag that predates maintenance support, backport
  the maintenance workflow and release tooling before pushing. Put the fix and its documentation in
  the package and prepare the next stable patch heading as on main. After checks, CI releases only that
  component and mirrors its tag in the monorepo. The split branch stays on main. CI then dispatches
  the Pages build on main, which includes the new tag alongside all the other versions.
- **The tag decides.** A heading whose tag `vX.Y.Z` exists is released: only what is missing of it is made,
  the split repository's GitHub Release at the tagged commit and the matching monorepo release,
  with the notes of the changelog as it is now. A tag of the version without `v` is of an older package
  of the same name (`exceptionally` `0.3.0`), whose changelog ends with it: the heading is skipped.
- **A heading without a tag is released only if**
  - it is `## [X.Y.Z] - YYYY-MM-DD` (or `-alphaN`, `-betaN`, `-RCN`) with notes under it,
  - `[Unreleased]` of the package is empty: a change listed after the heading and before its release
    is moved under the heading,
  - the version is in the series of the package and comes right after its highest tag in it (with or without `v`,
    Composer treats both spellings alike). The heading can name the next patch, its first pre-release,
    the next pre-release, or the stable version of the latest pre-release. A new series starts at `X.Y.0`
    or its first pre-release. A typo such as `0.1.14` for `0.1.4` is refused instead of published for good,
  - `[Unreleased]` of every monorepo package in its `require` is empty: the tests ran against the head
    of a dependency, a user installs its tag. So a fix across packages goes out together,
  - the repository is a split under its own name (`Repositories::isSplit()`): a tag pushed to an older package
    or to a renamed repository cannot be taken back.
- **All or nothing.** Everything is decided before anything is pushed. One reason not to release a package
  releases nothing: the job fails with the reasons of every package, and the push that fixes them releases all.
- **The steps, per package, dependencies first**: the lightweight tag `vX.Y.Z` at the split of the head, pushed
  to the split repository (it carries the commits, `main` there is left to the split job), then the GitHub Release
  with `target_commitish` set to that commit (GitHub tags the default branch if the target is omitted).
  A step that exists counts as made, a tag compared by its commit. If concurrent runs collide on a write, rerun the failed job. It reads
  the tags and releases again and completes any missing steps. The run stops at the first failed step,
  since a dependent would require a version that is not there, and the next release run continues it. The monorepo repeats the releases
  after the steps of every package, so it holds back none.
- **GitHub Releases are in the split repository**: the source of the package on Packagist, which users watch
  (`releases.atom`) and Dependabot and Renovate take notes from. The name is the tag, the body is the section
  of the changelog. The publisher sets `prerelease` for `-alphaN`, `-betaN` and `-RCN`. GitHub defaults
  `make_latest` to `true`, so the publisher always sends the flag. It sends `true` only for the package's
  highest stable version.
- **The monorepo repeats every release**: a GitHub Release `thesis/<name> X.Y.Z` at the tag `<name>/vX.Y.Z`
  of `thesis-php/thesis`. It is one feed of every package in the repository that is starred, and it names
  the commit of the monorepo of a version, with its tests (`git diff time/v0.3.1 time/v0.4.0`).
  - The tag is at the commit that the split commit of `vX.Y.Z` was made from, usually the release commit.
    It depends on the tag alone, so every run tags the same commit, whatever its head is. The run of an older
    commit than the one of the tag cannot tell it and leaves the monorepo to that run.
  - GitHub makes the tag with the release (`target_commitish`): the commit is in the monorepo already,
    so one request is the whole step. A release that exists counts as made.
  - The body is the section of the changelog under a line that links the release of the split repository:
    the archives that GitHub attaches are of the whole monorepo. `prerelease` and `make_latest` are those
    of the split repository, so the latest release of the monorepo is the last stable one of any package.
  - The split tags determine release versions. Maintenance builds check the base commit and dependency versions
    against split tags too. Exact-version documentation comes from those monorepo tags. Minor series pages can use a later
    documentation tag for that release. The `release-docs` skill publishes those tags in the monorepo
    only. Their form is `<package>/vX.Y.Z-docs-N`, with N starting at 1 (see `docs/README.md`).
  - Trap: GitHub refuses a tag at a commit whose `.github/workflows/` differ from the workflows on `main`
    (403 `Resource not accessible by integration`) to a token that may not write workflows. So the app has
    the permission Workflows and the job asks for it (`permission-workflows`). `GITHUB_TOKEN` cannot get it.
- **The workflow.** The release is a job of the workflow of the checks and `needs` them. A run of `main` has
  a concurrency group of its own (per `run_id`): in a shared group a newer run would replace a pending one,
  its release with it. Only a pull request cancels its older runs. A successful release on either branch dispatches the Pages build on main to pick up new tags.
  The release needs `fetch-depth: 0`:
  it splits the commit.
- **What the release does not check** is left to the author and the review of the release commit. A check
  is added when the mistake has happened, not in advance: each one multiplies the states of the others.
  - A new series above the tags and branches of an older package of the name, following our last series (`versions.md`).
  - A dependency changed since its tag in what its changelog does not list, a stable version that requires
    a dependency with only pre-releases, a lower bound that no tag meets.
  - An older heading can lack a tag if its push failed and a later release added a heading for a new series:
    merge its notes into the latest heading.
  - The notes of a GitHub Release against the tag: a missing one is made with the notes of the commit of the run,
    whatever the tag has, and one that exists is never updated. Both are edited by hand on GitHub,
    in the split repository and in the monorepo.
  - That the package is on Packagist: `github` registers it after its first split (`repositories.md`),
    and Packagist reads the tags made before.

## Decisions

- Rejected: a release that proves every release right before making it (the second design): our tags told
  from older ones by the history of the split, notes compared with the changelog of the tag, shipped files
  with `.gitattributes`, ranges with the previous release, a refusal that keeps back only the package
  and its dependents. Ten reasonable conditions multiplied into states that every review found a new hole in,
  before a single release was made, and reimplemented what composer resolves.
- Rejected: refusing only the broken package and its dependents: a state per package (refused, kept back,
  released) for one maintainer who fixes a changelog in minutes.
- Rejected: releasing only the headings that a push added (the first design): a push whose checks failed lost
  its release, a re-run ran the old flaky test again, and a dispatch needed passed checks for that very commit.
- Rejected: the release after the split job, or pushing `main` of the split repository: the split job fails when
  any package fails, a replaced run of it ends as cancelled, and a second writer of `main` races with the split.
- Rejected: reading a top heading that is not a version the release writes (`0.5.0-rc.1`) as an older package's:
  their headings are a fixed set (`exceptionally` 0.3.0, `formatter` 0.1.0) and all parse.
- Rejected: any version higher than the last tag instead of the next one: a typo would be published for good.
- Rejected: releasing by a tag of the monorepo (`<name>/vX.Y.Z` split into `vX.Y.Z`), and pushing maintenance branches
  to the split repositories: a patch only needs its tag. The package release tags of the monorepo repeat
  the tags that the release pushed.
- Rejected: releasing the commit that added the heading (`git blame`): a fix on the same day does not change
  the line, and a later edit of the line moves it away from the tag.
- Rejected: package release tags pushed by hand: the version is written twice, the tag is public before anything checks it,
  and GitHub starts no workflow for a push of more than three tags.
- Rejected: releases in the monorepo only: Packagist, Dependabot, Renovate and the users of a package look
  at its repository.
- Rejected: one release of the monorepo per run with every package of it: it has no name that a re-run
  would find, so a run that failed halfway would make two of them or none.
- Rejected: the tag of the monorepo at the head of the run: two runs would tag different commits, and a head
  that changed the package after its tag would be tagged as the version.
- Rejected: a package release tag of the monorepo without a GitHub Release (no feed for the same step), a release that only
  links the split repository (a feed that says nothing).
