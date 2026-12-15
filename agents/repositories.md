# Split repositories

Read before touching the split, the repositories of the packages on GitHub or their settings.
The implementation (`bin/monorepo github`, `split` and `packagist`) is in `tools/monorepo/AGENTS.md`,
the versions are in `versions.md`, the tags and the releases in `releases.md`.

The monorepo `thesis-php/thesis` holds every package in `packages/<name>/`, while composer installs `thesis/<name>`
from a repository of its own. Those repositories are copies of what their directories ship, with the history of it:
a change made there would be lost on the next split or would diverge from the monorepo.

## Rules

- **Split.** CI splits `packages/<name>` of `main` with `bin/monorepo split` (`make split`) and pushes it to `main`
  of `thesis-php/<name>` (`versions.md`), the tags are pushed by the release (`releases.md`). The split keeps
  the history of the directory and is deterministic, so the pushes are never forced. How a split commit is written
  is ours to keep stable: a change to it rewrites every split repository.
- **Only what is shipped.** A split has the entries of the package that `packages/<name>/.split` of the commit
  lists (`manifests.md`): `src/`, `composer.json`, `LICENSE`, `README.md`, `CHANGELOG.md`, `CONTRIBUTING.md`,
  `SECURITY.md`, `skills/` and the top-level entries in `dist` of the manifest (a polyfill, resources that `src/`
  loads). The tests, the manifest and `AGENTS.md` stay in the monorepo, so the repository is exactly what composer
  installs, from the archive and from source alike, and a commit that changes only the rest is not a commit
  of the split.
  A package without the list is split whole: that is the history before the lists.
- **Push by an app.** A GitHub App of the organization pushes the splits and manages the repositories:
  its id and key are `vars.BOT_CLIENT_ID` and `secrets.BOT_PRIVATE_KEY` of the monorepo.
- **Read-only.** A split repository has pull requests, issues, wiki, projects and discussions disabled.
  Two rulesets, on all branches and on all tags, forbid creation, update, deletion and force pushes to everyone
  but the app, the owners of the organization included. Rulesets of a repository are free for public repositories,
  so no paid plan is needed. A contribution is a pull request to the monorepo only: the homepage of a split
  repository links its directory there, and `make sync` writes a note that says so under the title of `README.md`
  of every package, since GitHub and Packagist show only the README.
- **Settings come from the manifests.** `bin/monorepo github` brings every `thesis-php/<name>` to the state
  derived from `packages/<name>/package.php` and `monorepo.php`: it creates the missing repository, sets
  the description, the topics (`keywords` of the manifest), the homepage (`packages/<name>` in the monorepo),
  the disabled features and the rulesets. Of the monorepo `thesis-php/thesis` it sets only the description
  and the topics, from `description` and `keywords` of `monorepo.php`: the rest of it is set by hand (below).
  GitHub itself is the state, the command is idempotent and deletes nothing.
  CI runs it before the split, so a new package gets its repository with its first push.
- **The monorepo is set by hand.** It has four rulesets:
  - `linear history`: every branch requires linear history. Nobody can bypass this rule.
  - `main`: only `@vudaltsov` can bypass the restrictions on creating, deleting or force-pushing `main`. The splits copy its history
    and are never force-pushed, so a rewritten `main` could not be pushed to any package.
  - `tags of the release only`: only the app can create, update or delete tags outside
    `refs/tags/*/v*.*.*-docs-*`.
  - `immutable documentation tags`: users with write access can create tags matching that pattern.
    Updates, deletions and force pushes are blocked for everyone. These tags stay in the monorepo.
    Packagist reads package versions from the split repositories.

  They are named unlike the rulesets of a split: a split is told by the names of its rulesets.
  The settings: private vulnerability reporting (`SECURITY.md` of every package sends a report there),
  `GITHUB_TOKEN` of a workflow read-only by default and unable to approve a pull request (a job asks
  for more in `permissions`), secret scanning with push protection, immutable releases (the tag of a release
  cannot be moved or deleted, its title and notes can still be edited).
- **Packagist.** Before the first push, `github` adds the Packagist webhook to each repository.
  Any webhook to its URL counts, including the GitHub integration used by older packages.
  After `split`, `packagist` registers missing packages in the same CI run. Packagist reads `composer.json`
  immediately and refuses an empty repository. Waiting for the next push left new packages unavailable.
  Both commands use the main API token of a maintainer of `thesis` (`vars.PACKAGIST_USERNAME`, `secrets.PACKAGIST_TOKEN`).
  Packagist creates no package with the safe one. The app needs the permission of repository webhooks.
  The abandoned flag of a reused name is not touched (below).
- **Older repositories of the same name.** `github` refuses a repository that exists without the rulesets
  of the split: the organization holds older packages under the same names, and taking one over is a decision,
  not a side effect of a push. A package named like an older repository fails CI until that repository is renamed,
  deleted or taken over (below). The old name of a renamed repository is free: it only redirects,
  and a reused name loses that redirect (`thesis-php/time` to `thesis-php/time-span`). The abandoned flag
  of a reused Packagist package is removed by hand.
- **Taking over an older repository** is done once, by hand: its own rulesets are deleted, its open issues
  are moved or closed (`github` turns the issues off), branches that are still needed are merged or moved
  to the monorepo, and the rulesets of the split are added. Nothing is force-pushed: the split creates `main`
  where it is missing and fast-forwards it where it pushed already (`amqp`, `exceptionally`).
  The read-only ruleset covers every branch and tag, so the older series end there: they are installable
  as before and get no more commits or tags. The split pushes nothing to a repository without the rulesets
  of the split or to a name that redirects to a renamed one (`Repositories::isSplit()`).

## Decisions

- Rejected: the rulesets and the settings of the monorepo by `github`: one repository and constants,
  not a state derived from the manifests, and a ruleset to drop is deleted by hand anyway.
- Rejected for now: a required pull request and required checks on `main`. Everyone who pushes commits to `main`
  directly and would bypass them, and the release waits for the checks itself. With contributors: one job
  of `ci.yaml` that needs the others, since a matrix job is named by its package and changes with the manifests.
  Required signatures: the commits are not signed.

- Rejected: the split as an exact copy of the directory, with `.gitattributes` leaving the rest out of the archive
  only (`tools/monorepo/AGENTS.md`).
- Rejected: `git subtree split`: walks the whole history on every run. Actions that copy files into a new commit:
  no history, no deterministic commits, so every split is a new commit.
- Rejected: splitsh-lite. It links libgit2 through git2go v34, which needs libgit2 1.5 exactly: neither the runners
  of GitHub nor the PHP image have it, so CI built it from source on every push (53 of the 79 seconds of the job).
  `bin/monorepo split` gives the ids splitsh gave for the history so far, so the switch rewrote nothing.
  Also rejected: a fork of splitsh with a prebuilt image (still cgo pinned to libgit2 1.5, plus an image to publish),
  a tool in Go (a toolchain to distribute for a few git commands and a loop), caching the image of splitsh
  (the same dependency on an unmaintained binding).
- Rejected: a workflow that closes pull requests: GitHub can disable them (`has_pull_requests`).
  An archived repository as read-only: the app could not push to it either.
- Rejected: deploy keys or a personal token: a key per repository is a secret per package, a token belongs
  to a person, neither can create repositories for the organization.
- Rejected: Terraform (a state of its own and a second description of the packages), the settings app of Probot
  (a configuration file in each repository and weak support of rulesets).
- Rejected: leaving the older branches out of the read-only ruleset: an exception per package in the manifests
  for series that nobody maintains.
- Rejected: importing the history of an older repository into the monorepo to continue its branches: the split
  drops signatures, so the commits of GitHub's web interface get other ids anyway, and the monorepo gets foreign
  history.
