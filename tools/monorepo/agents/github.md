# GitHub repositories and Packagist

## GitHub

- `github` (`Internal\GitHub\Repositories`) applies the [repository settings](../../../agents/repositories.md)
  to `thesis-php/<dir>`. It creates missing repositories, updates settings that differ, creates or replaces
  the two rulesets and adds the Packagist webhook. In the monorepo it updates only the description and topics.
- Compare topics as a set. GitHub sorts them itself. For JSON, compare only the keys sent (`Json::canonical`).
  GitHub returns extra keys in its own order. Check for `main` only when changing the default branch.
  The repository response already names the default.
- CI uses the app token. Preview locally with `GITHUB_TOKEN=$(gh auth token) make github ARGS=--dry-run`.
- Keep the organization, default branch and app ID as `Repositories` constants. These are infrastructure
  settings that nobody writes by hand in `Config`.
- Use `file_get_contents()` with a stream context behind the GitHub `Api` interface. A few JSON requests
  need no client library. Tests use `FakeApi`.

## Repository identity

- `github` refuses an existing repository without our rulesets. If GitHub redirects the name of a renamed
  repository (`full_name` differs), the name is free. Creating a repository there ends the redirect.
- Before pushing, `split` checks both the name and the split rulesets with `Repositories::isSplit()`
  and `GITHUB_TOKEN`. GitHub redirects both the rulesets API and `git push` to a renamed repository.
  Rejected: relying on a failed push. If an older package lacks `main`, the push creates the branch
  without needing a fast-forward. This is how the app created `main` in the older `amqp` and `exceptionally`.
- Keep `Repositories::HELD_BACK` consistent across repository setup, [split pushes](split.md) and registration.
  A package awaiting a manual takeover must skip all three.

## Registration and partial failures

- After the push, `make packagist` registers missing packages. Read `GET packages/list.json?vendor=thesis`
  once and check only missing names with `GET packages/<name>.json`. The vendor list can lag behind
  a recent registration. Packagist caches an individual 200 for hours but does not cache a 404.
  `make packagist ARGS=--dry-run` lists missing names without credentials. Only writes need
  `PACKAGIST_USERNAME` and `PACKAGIST_TOKEN`.
- A package failure fails the job while the other packages continue. `github` collects errors per repository.
  CI runs `split` even after a failed `github`. The pushes run in parallel and `split` reports every failure
  at the end. CI runs `packagist` even after a partial failure. Before registering a package, `packagist`
  verifies the split and its `main` branch with `GITHUB_TOKEN` and reports errors per package.
