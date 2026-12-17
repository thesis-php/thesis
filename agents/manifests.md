# Manifests, dependencies and packages

Read before changing a manifest or `monorepo.php`, adding a dependency, a package or a file of functions or constants,
or changing the public API of a package that others use. How the generator works is in `tools/monorepo/AGENTS.md`.

## Rules

### Manifests and generated files

- Use `.yaml` for YAML files wherever the tool accepts it. GitHub issue forms and their `config.yml`
  use `.yml`.
- Set `documentation` to a `Documentation` object with its required `ComponentGroup` and a Lucide or custom theme icon
  to publish the package’s README on the documentation site. Omit it to keep the package off the site.

- `packages/<name>/package.php` returns a `Thesis\Monorepo\Manifest` and is the only place to declare a package's
  description and dependencies. `monorepo.php` is the root config: PHP constraint, authors, tools
  and composer plugins of the root.
- List authors in order of their contribution to the project and keep `Contributors` last.
- Generated from the manifests and `monorepo.php` by `make sync`, never edited by hand:
  - `packages/<name>/composer.json` and the root `composer.json`,
  - `LICENSE` of the root and of every package, from the year in the manifest,
  - the head of `packages/<name>/README.md` (the title, description, badges and split repository note)
    and `packages/<name>/CONTRIBUTING.md` and `SECURITY.md`,
  - `packages/<name>/.split`: what the split repository, and so every install, has (`repositories.md`),
  - `skills.json` (`sources`),
  - the forms of issues in `.github/ISSUE_TEMPLATE/` (the dropdown of the split repositories),
  - `.github/codecov.yaml`: a component of Codecov per package with `tests/` (`tests.md`),
  - the matrices of the jobs of `ci.yaml` that run per package, each under its marker
    (`Matrices`): `test-alone` (every PHP below the monorepo that `php` of the manifest allows, plus
    the lowest and monorepo versions on 32-bit PHP for `bit32Testing`), `coverage` (`tests/` without `requireFullMsi`),
  - the `infect` marker in `mutations.yaml`: packages with `requireFullMsi` for the Mutation tests workflow,
  - the package catalog in the root `AGENTS.md` and the table of packages in the root `README.md`,
    from the descriptions.
- The configs of the tools take what a package says about itself from the manifests (`Monorepo::load(__DIR__)`),
  never from the layout of `packages/`: the exceptions (`optional`, `skip`, through `Tools`), the Testo suite
  of a package with `tests/`. The settings of a tool itself stay in its config:
  the plugins of every suite are in `testo.php` (`PhpErrorsPlugin`: a PHP error fails the test).
- **No list of packages is written by hand**, in a config, a workflow or a Makefile: what is done per package
  is derived from the manifests and the layout of a package (`tests/`), by the configs through `Tools`
  or by `make sync` into a generated file or a marked part of one. A package takes part or not by a field
  of its manifest (`mutationTesting`, `bit32Testing`), so a new package is in every list by its manifest alone.
  Examples in the text of a topic or a README are not lists.
- An exception of a package to a tool is declared in its manifest (`optional`, `skip`), never in a config.
  PHPStan errors are ignored in the code instead, by `@phpstan-ignore identifier (reason)`.

### Descriptions and keywords

- In both a package manifest and `monorepo.php`, write `description` as one sentence of at most 100 characters,
  including spaces and punctuation. Lead with the reason someone would install the package.
- Use a noun phrase when it names the benefit clearly, as in “Native structured concurrency for PHP.”
  When the action says it better, start with a verb in the third person, as in “Turns PHP errors into exceptions.”
  Generic openings like “Functions for” bury the action. Cut vague praise like “simple” or “straightforward”.
  Leave the feature list to the README.
- `keywords` of a manifest and of `monorepo.php` go to `composer.json` and are the topics of the repository
  on GitHub (`repositories.md`), so `make sync` checks them by the rules of a topic.
- When features change, review the package keywords and, for changes across the ecosystem, the root keywords.
  Update the description when the main purpose changes. Packagist and GitHub use both fields for discovery.

### A package

- Name an integration after the external project, for example `thesis/testo`. The vendor identifies Thesis
  and the description says what the integration does. Add a suffix only to distinguish separate packages
  for the same project.
- `packages/<name>/` holds `package.php`, `src/`, `tests/`, `README.md`, `CHANGELOG.md` (`changelogs.md`),
  `AGENTS.md`, `LICENSE`, `CONTRIBUTING.md`, `SECURITY.md` and optionally `skills/` and `benchmarks/`
  (`benchmarks.md`). Without `tests/` (`thesis/phpstan`, checked by `make phpstan`) the package gets
  no Testo suite and no `autoload-dev`.
- `nestedNamespace: true` splits the package name at the first hyphen. Later words form one component name,
  so a package named `cache-in-memory` would map to `Thesis\Cache\InMemory\`.
- `rootEntry: true` maps `src/` and `tests/` to the parent of the package namespace.
  For example, `http-client` with `nestedNamespace: true` maps `src/Client.php` to `Thesis\Http\Client`. The root `composer.json`
  lists both directories under that prefix. See [php-api.md](php-api.md) for which symbols belong there.
  A root class lives in `src/Dispatcher.php`, for example, and its test in `tests/DispatcherTest.php`.
  Root functions share `src/api.php`. Other declarations live under `src/<Name>/` and `tests/<Name>/`,
  for example `src/Dispatcher/Internal/` and `tests/Exceptionally/helpers.php`.
- A new package is made by hand after an existing one, then `make sync`. Its `AGENTS.md` starts with
  the sections "Invariants that must not be broken" and "Decisions" (what was rejected and why).

### Functions, constants and eager files

- Choose [a function or a method](php-objects.md#functions-methods-and-constructors) first.
  Put functions and namespace constants in `api.php` or, in an `Internal` namespace, `internal.php`.
  A large API can split functions by topic within the same namespace. Test helpers live in `tests/helpers.php`.
  Give code that runs at load time its own file.
- If only one internal class reads a namespace constant such as `const ROOT_SCOPE = new Scope()`,
  declare it in that class's file. PSR-4 loads the file with the class. Reading the constant alone
  does not trigger autoloading.
- `make sync` uses `EagerFiles` to find PHP files in `src/` and `tests/` without a class, interface, trait or enum.
  It lists them in path order in `autoload.files` and `autoload-dev.files`.
  Eager files must not depend on each other at load time.
- List only additional eager files in the manifest's `files` and `devFiles`. These include files outside
  `src/` and `tests/` (such as `amqp/codegen/generate.php`) and class files with constants that callers need
  before the class is autoloaded.
- Run `make sync` after adding an eager file or CI fails. Deleting one breaks `vendor/autoload.php`,
  so `make sync` cannot run. First remove its entry from the `composer.json` files by hand and run
  `composer dump-autoload`.

### Dependencies

- Declare each entry in a package's `require` and `requireDev` as a `Dependency` with its Composer name
  and an optional version constraint (default `*`). Add a `purpose` when it explains a package-specific use
  or version bound that readers cannot infer from the requirement. The site shows runtime purposes from
  `docs/dependencies/<package>.json`, generated by `make sync`. Optional extensions use the explanation in `suggest`.

- Split Composer manifests include `require-dev` for packages with `type: 'project'`. Libraries ship runtime
  requirements only. For isolated tests,
  `make test-alone` generates a Composer manifest with the dev sections directly from the package manifest
  in the temporary copy. The generator runs on the monorepo PHP before Composer installs on the target PHP.
  Composer resolves monorepo dependencies from the checkout through a path repository. Each package uses
  its alias for `dev-main`, so a new series can be tested before the split runs or Packagist indexes it.
- A package declares what it needs in `require` and `requireDev` of its manifest, with its own constraints.
  Which packages may depend on which is decided case by case, the tooling enforces no structure.
- When a monorepo dependency uses the default constraint, the generator writes the range of the series
  of the dependency instead (`^0.1`), so a release does not touch the manifests (`versions.md`). Every manifest
  declares the series of its package, `version: '0.1'`.
- One `vendor/` and one lock for the whole monorepo. The root `composer.json` takes, for every external dependency,
  the constraint that lies within all the others, so no package is tested with a version it does not allow.
  When there is none, `make sync` fails: narrow one of the constraints.
- The shared autoloader hides a dependency missing in a manifest: the code of a package references only itself
  and the monorepo packages it requires (`requireDev` counts for `tests/`).

### Changing a package others use

- When you change the public API of a package, find its users (`grep -rl 'Thesis\\Async\\' packages/*/src`)
  and fix them in the same change. Atomic changes across packages are the reason this is a monorepo.
- `thesis/phpstan` gives the types that PHPDoc cannot express (a type per key of `all()`), knowing
  the functions of other packages by name and semantics. The PHPDoc stays the contract and is fixed in the package
  wherever generics can express the type. A change of a function the extension describes changes it too:
  run `make phpstan` to check the extension's `types/` fixtures.

## Decisions

- Rejected for the root entry: a free `namespace:` prefix in the manifest (it let `exceptionally` put
  `Thesis\Internal\` and its test helpers in the root, which could cause name collisions with another package),
  and `Thesis\<Name>\` for `src/` with the root class in `classmap` (it saves `src/<Name>/`, but
  `composer dump-autoload -o` of every user warns that the file does not comply with psr-4).
- Rejected for eager files: one `autoload.files.php` per scope that `require_once`s them (most held
  a single line, a forgotten line showed only as an undefined function in the tests), listing every file
  in the manifest (bookkeeping that the code already says), runtime `glob()` (a cost for every user,
  magic by file name), `functions.php` (holds constants too).
- Rejected: moving functions to static methods just for lazy loading. It makes the public API harder to use.
  Even for internal functions, long-lived workers pay the startup cost only once.
  At `c01c90b4`, omitting all 51 internal functions while keeping constants and initialization
  saved 2 µs with warm OPcache and 0.67 ms without it (median of 300 Composer loads on PHP 8.6.0, Linux x86-64,
  all Thesis runtime files in `autoload.files`). This leaves out the cost of loading classes on first use.
- Rejected: `testo.php` generated by `sync`. It only repeated the directories of `packages/` and `tools/`,
  and the plugins of every suite had to live in a handwritten `testo.plugins.php` of the root beside it.
  Rejected too: `packages/<name>/testo.plugins.php`, a second file of what the package declares.
