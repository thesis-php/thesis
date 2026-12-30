# Contributing to Thesis

Open issues and pull requests in the [Thesis monorepo](https://github.com/thesis-php/thesis).
Each package has its source and tests under `packages/<name>/`.

## Issues

[Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) or
[request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) and choose the affected package.
For bugs, include the package version, code to reproduce the problem, and the expected and actual results.

[Report security vulnerabilities privately](https://github.com/thesis-php/thesis/security/advisories/new).

## Pull requests

If you're outside the Thesis core team, submit all changes through a pull request.

1. Fork the monorepo, clone your fork and run `make i`. You need Git, Docker and Make.
2. Change the package and cover the change with a test. For example, when working on the dispatcher,
   run `make test P=dispatcher`, `make phpstan P=dispatcher` and `make fix P=dispatcher`.
3. Describe user-visible changes under `[Unreleased]` in the package changelog. Leave version headings to the maintainers.
4. If you change a package manifest, run `make sync` and commit the generated files with it.
5. Run `make check` and open a pull request against `main`.

## Core team

Core team members can push directly to `main` without a pull request or prior approval.
This keeps routine work moving when another maintainer is unavailable.

Agree on significant architectural changes with the team before implementing them.
A conversation in chat is enough. Open a pull request when a second opinion would help,
especially for changes to public APIs, shared infrastructure or several packages at once.

Before pushing, make sure the relevant checks pass locally. Keep history linear by
rebasing or squashing where needed. If your change breaks CI, fix it or revert it.
