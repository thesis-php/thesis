# Generating files

See [manifests](../../../agents/manifests.md) for the inputs and outputs of `make sync`. When changing
`dist`, `bin` or the files a package ships, read [package contents](split.md#package-contents).

## Composer

- Generate every `composer.json` entirely from typed properties of `Manifest` and `Config`. A key needs
  a property. Never read keys back from the current file. Write `type` (default `library`) and `extra` as given.
  Composer intentionally leaves `extra` open for plugin configuration such as phpstan/extension-installer
  in `packages/phpstan`.
  Rejected: merging a raw array of keys last (bypasses the model) and a library to model `composer.json`
  (symplify/composer-json-manipulator is abandoned and our DTOs already model the file).
- Compare generated JSON by meaning. `composer normalize` owns the formatting of `composer.json`.
- `Requirements` resolves PHP and external dependencies with composer/semver and reports all conflicts together.
  Include platform requirements (`php-64bit`, `ext-*`) from each manifest's `require` in the root too.
  One `vendor/` serves the monorepo. `Config` has no [common package platform](../../../agents/platform.md).
- A Composer project can set `devMain: true` to install every Thesis dependency from `dev-main`.
  Pin the runtime tree in `require` and additional dev dependencies in `require-dev`. Composer accepts
  stability overrides only from the root project. Keep declared constraints on external dependencies.
- A named argument such as `class:` also produces `T_CLASS`. Check for the colon when discovering eager files.
- `test-composer` uses [checkout dependencies](../../../agents/manifests.md#dependencies) for `make test-alone`.
  Composer ignores each dependency's `autoload-dev`. Load only the shared files named in `testFiles` on a
  `requireDev` dependency, from its installed path. The root already loads every package's tests.
  Split manifests must never depend on test files that stay in the monorepo.

## Quality tools

- Keep PHP CS Fixer, Rector, PHPStan, composer-dependency-analyser, Infection, Tally and composer-normalize
  in `requireDev` of `monorepo.php`. The lock file pins their versions. Root configs use the default names,
  so `make` passes no `--config`.
  Rejected: tools from the Docker image. Rebuilding the image changed versions for the same commit.
- Model package exceptions as typed `Manifest` fields with package-relative paths. Root configs use
  `Tools::of(Monorepo::load(__DIR__))` because the tools in `vendor/` load our autoloader. Keep the loops
  over packages in `Tools` so configs such as `.php-cs-fixer.php` contain only tool settings and calls.
  `sync` also calls `Tools` and rejects missing paths, catching stale skips after renames.
- `FixerSkip` and `RectorSkip` require a reason. A fixer skip excludes the whole file because PHP CS Fixer
  cannot disable one rule per file. Keep `@phpstan-ignore` in code. It targets a specific error and reports
  itself when obsolete. [Ignore mutants](../../../agents/mutations.md) in code too, so `infection.json5`
  takes nothing from manifests.
- For composer-dependency-analyser, `optional` covers a dev dependency used in `src/` behind a check.
  It covers all of `src/`. Per-file paths add bookkeeping and still hide a forgotten check. Register the
  exception only while the root has a dev dependency. Once another package requires it at runtime,
  the analyser reports the exception as unused.
- Rejected: generating arrays in `tools/manifests.php` for configs to `require` when tools in the Docker
  image lacked our autoloader. PHP CS Fixer and Rector had to skip this file to avoid fighting `sync`
  over imports and their order.

## READMEs and badges

- `sync` rejects links out of a package README. Paths like `../async` or `/AGENTS.md` work only in the monorepo.
  GitHub resolves a leading slash from the repository root. Both the split and Packagist show the package alone.
  Link another package by `https://github.com/thesis-php/<name>`. Skip examples in fenced blocks and inline code.
- Generate four adjacent Markdown regions (`title`, `description`, `badges`, `repository`). Use the manifest's
  `title` or the words of the directory name for consistent titles. Take the description from the manifest.
  The [split repository](../../../agents/repositories.md) lacks tests and pull requests, so the note explains
  where to contribute. If markers are missing, add them at the top and replace the title. Leave everything
  after the markers to the author. Link published guides from the header. The site includes the description
  and badges when present in the tagged README.
- Generate a consistent set of badges. Show Packagist's PHP requirement, the split release, the license
  and the level from `phpstan.neon`. The license badge links to the split's `LICENSE` and shows MIT even
  before the first release.
- For [coverage and mutation scores](../../../agents/coverage.md), use the package's Codecov component
  in the generated `.github/codecov.yaml` and its Stryker Dashboard module. Serve coverage through Shields.io
  because Codecov may return 403. Without `tests/`, omit both component and badge to avoid showing 0%
  for code checked by another tool (`phpstan`). Only packages in `infect` (`requireFullMsi`) get a mutation badge.
  Otherwise no score reaches the dashboard and the badge says `unknown`.
- Rejected: the monorepo CI badge (same for all packages) and Packagist downloads (near zero for new packages).
- Generate the [package catalog](../../../agents/packages.md) and the root README table from the manifests.
  The table shows each library's release badge. Composer projects have separate links.

## Contribution and security policies

- Under the split note, link the monorepo's bug and feature forms, the changelog and `CONTRIBUTING.md`.
  Generate `.github/ISSUE_TEMPLATE/bug.yml` and `feature.yml` with a package dropdown for exact names.
  Rejected: prefilling `?package=thesis/<name>`. GitHub fills only text fields from a query, saving a click
  but allowing typos. The `labels` parameter requires rights a reporter lacks.
- Generate and ship `CONTRIBUTING.md` and `SECURITY.md` so GitHub shows them in every split. Explain issues
  and pull requests in the monorepo with commands scoped to the package. Direct private vulnerability reports
  to the monorepo under its `SECURITY.md`. Set Composer `support` (issues, source, security) to the monorepo,
  or Packagist would link to disabled split issues.
  Rejected: adding the note during the split, which copies committed files unchanged. A README “Contributing”
  section repeated the note, and a separate file has room for the steps.

## Workflow matrices

- `Matrices` replaces the key under `# <job> (generated by bin/monorepo sync, do not edit)` in `ci.yaml`.
  Replace the key's line and all lines indented deeper than the marker. YAML indentation ends the key
  without a closing marker. Leave other workflow text to the author. One item per line makes a new package
  a one-line addition instead of editing a 400-character line. `sync` rejects unknown jobs and missing markers.
  The Mutation tests workflow filters its generated `PACKAGES` list against the diff before starting package runners.
- `test-alone` covers PHP minors from the manifest's `php` lower bound through the minor before the monorepo's PHP.
  Keep both in one major because the numbers alone cannot identify its last minor. With `bit32Testing`, add
  the minimum and monorepo PHP versions on 32-bit PHP, counting a shared version once. GitHub rejects an
  empty matrix because the job lacks a vector.
- Rejected: generating the whole workflow (steps and comments in a PHP heredoc) and listing packages at run time
  (`ls packages/*/tests` costs an extra runner before the matrix and sees only the layout, missing the manifests).
