# Contributing to Thesis

Open issues and pull requests in the [Thesis monorepo](https://github.com/thesis-php/thesis).
Each package has its source and tests under `packages/<name>/`.

## Issues

[Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) or
[request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) and choose the affected package.
For bugs, include the package version, code to reproduce the problem, and the expected and actual results.

[Report security vulnerabilities privately](https://github.com/thesis-php/thesis/security/advisories/new).

## Pull requests

1. Fork the monorepo, clone your fork and run `make i`. You need Git, Docker and Make.
2. Change the package and cover the change with a test. For example, when working on the dispatcher,
   run `make test P=dispatcher`, `make phpstan P=dispatcher` and `make fix P=dispatcher`.
3. Describe user-visible changes under `[Unreleased]` in the package changelog. Leave version headings to the maintainers.
4. If you change a package manifest, run `make sync` and commit the generated files with it.
5. Run `make check` and open a pull request against `main`.
