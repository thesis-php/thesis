# Publishing package releases

See [release preparation](releases.md) for eligibility, maintenance branches and manual checks.
Read [the release command](../tools/monorepo/agents/release.md) when changing `bin/monorepo release`.

## CI and retries

- The [release job](../.github/workflows/ci.yaml) needs the checks in the same workflow.
  Use `fetch-depth: 0` to split the commit. Give each push its own concurrency group by `run_id`.
  A shared group would let a newer run replace a pending run and lose its release.
  Only pull requests cancel older runs.
- `make release` publishes packages in dependency order. For each package push the lightweight `vX.Y.Z`
  tag at the split of the head. This sends the commits too. Leave `main` to the split job.
  Create the GitHub Release with `target_commitish` set to that commit. Without it GitHub tags
  the default branch. Mirror releases in the monorepo only after all packages finish so a mirror
  failure cannot hold back a package.
- An existing step counts as complete. Compare tags by commit. Stop on the first failed write because
  a dependent would require a missing version. After a failure or a concurrent write, rerun the job
  or wait for the next push that changes a package changelog. The job rereads tags and releases and
  resumes from missing steps.
- After a successful release from either branch, CI dispatches the Pages build on `main` to pick up new tags.

## Split repositories

[Split repositories](repositories.md) are the source for Packagist. Users watch `releases.atom` and
Dependabot and Renovate read notes there. Name each GitHub Release after the tag. Use the changelog
section for the body. Set `prerelease` for `-alphaN`, `-betaN` and `-RCN`. Always send `make_latest` because
GitHub defaults to `true`. Set it to `true` only for the package's highest stable version.

## Monorepo mirrors

- Mirror every release as `thesis/<name> X.Y.Z` at `<name>/vX.Y.Z` in `thesis-php/thesis`.
  This gives people who star the monorepo a single feed and identifies each version's commit
  with its tests (`git diff time/v0.3.1 time/v0.4.0`).
- Tag the monorepo commit that produced the split tag's commit, usually the release commit.
  This gives the same result on every run. An older run cannot identify the origin of a later tag,
  so it leaves the mirror to the run that produced it.
- GitHub creates the tag with the release using `target_commitish`. One request suffices because the
  commit already exists in the monorepo. Skip an existing release.
- Start the body with a link to the split release because GitHub attaches archives of the whole monorepo.
  Follow with the changelog section. Copy `prerelease` and `make_latest` from the split, so the latest
  monorepo release is the last stable release of any package.
- When `.github/workflows/` differs from `main` at the commit, GitHub rejects a tag without workflow write
  access (403 `Resource not accessible by integration`). Grant Workflows to the app and request
  `permission-workflows` in the job. The default `GITHUB_TOKEN` cannot get it.
- Split tags decide package versions. [Minor series pages](../docs/AGENTS.md) use the newest stable
  monorepo tag in that series or a later documentation tag for that release.
  [release-docs](../skills/release-docs/SKILL.md) publishes `<package>/vX.Y.Z-docs-N` only in the monorepo,
  starting at 1. See the [site guide](../docs/README.md).

## Decisions

- Rejected: releasing after the split job or pushing split `main`. Any package can fail the split job,
  a superseded run ends as cancelled and two writers of `main` would race.
- Rejected: releasing from a monorepo tag (`<name>/vX.Y.Z` split into `vX.Y.Z`) or pushing maintenance
  branches to splits. A patch needs only its tag. Monorepo release tags mirror published split tags.
- Rejected: releasing the commit that added the heading (`git blame`). A same-day fix leaves the line
  unchanged and editing it later moves it away from the tag.
- Rejected: pushing package release tags by hand. It repeats the version, exposes the tag before checks
  and triggers no GitHub workflow for more than three tags in one push.
- Rejected: monorepo-only releases. Packagist, Dependabot, Renovate and users look at the package repository.
- Rejected: one combined monorepo release per run. A retry has no stable name to find, so a partial failure
  could produce two releases or none.
- Rejected: tagging the head of the run. Retries could tag different commits or include later changes.
- Rejected: a monorepo package tag without a GitHub Release (no feed for the same step) or a release that
  only links to the split (no information in the feed).
