# Package layout and autoloading

Read [manifests](manifests.md) when creating a package or changing its manifest.

## Creating a package

- Name an integration after the external project, for example `thesis/testo`. The vendor identifies Thesis
  and the description says what the integration does. Add a suffix only to distinguish separate packages
  for the same project.
- Start by hand from an existing package, then run `make sync`. Under `packages/<name>/` keep `package.php`,
  `README.md`, [CHANGELOG.md](changelogs.md), `AGENTS.md`, `LICENSE`, `CONTRIBUTING.md` and `SECURITY.md`.
  Start the agent instructions with "Invariants that must not be broken" and "Decisions" (what was rejected and why).
- Use `src/` for library code and `tests/` for its tests. A package without `tests/` gets no Testo suite or
  test namespace in `autoload-dev`. For example, PHPStan checks `thesis/phpstan` through its type fixtures.
  A package may also have `examples/`, `skills/` and [benchmarks/](benchmarks.md).
- The [split](repositories.md#split-contents) includes `examples/`. Link examples with relative paths in the README
  so each tag points to its own scripts. Run `make sync` after adding the first example. Use
  `require __DIR__ . '/bootstrap.php';` to load Composer from the monorepo, a standalone clone or the installing project.
  Remove the entire `examples/` directory with the last example or `sync` will keep generating the bootstrap.

## Namespaces

- Public symbols normally live in `Thesis\<Name>\`. A main entry point named after the package may live
  in `Thesis\`, for example `Thesis\Dispatcher` or `Thesis\exceptionally()`. Its test may live there too
  (`Thesis\DispatcherTest`). Keep internals, test helpers and fixtures under the package namespace.
- If an interface or abstract class defines a class's main role, name the namespace after that base type
  (`Middleware\FollowRedirects`), even for one implementation (`HostResolver\Dns`). `Socket` stays in `Net`
  because `Reader` covers only one capability. Group values and events by subject (`InetAddress`, `Event\TaskCreated`).
- Omit the base type's name as a suffix. If PHP reserves the shorter name, choose another (`Cache\None`).
- Import clear names directly (`errorHandler: new ProblemDetails()`). Qualify ambiguous or conflicting names
  with the base type (`new Handler\Stream($output)`, `new Formatter\Json()`).
- Root function variants must perform the same operation and start with the full entry point name,
  as in `exceptionally()` and `exceptionallyIfReported()`. Check for collisions because all packages share
  `Thesis\`. Independent operations belong in the package namespace, as in `Thesis\Async\`.
- `nestedNamespace: true` splits the package name at the first hyphen. Later words form one component name,
  so a package named `cache-in-memory` would map to `Thesis\Cache\InMemory\`.
- `rootEntry: true` maps `src/` and `tests/` to the parent of the package namespace.
  For example, `http-client` with `nestedNamespace: true` maps `src/Client.php` to `Thesis\Http\Client`.
  The root `composer.json` lists both directories under that prefix.
  See [symbol visibility](php-api.md#symbol-visibility).
  A root class lives in `src/Dispatcher.php`, for example, and its test in `tests/DispatcherTest.php`.
  Root functions share `src/api.php`. Other declarations live under `src/<Name>/` and `tests/<Name>/`,
  for example `src/Dispatcher/Internal/` and `tests/Exceptionally/helpers.php`.

## Functions, constants and eager files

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
- Run `make sync` after adding or removing an eager file or CI fails. Removing one can break
  `vendor/autoload.php` before `bin/monorepo` starts. To recover, copy the root `composer.json` to
  `composer.bootstrap.json` beside it. Remove the stale paths from the copy only. Run
  `make run CMD="env COMPOSER=composer.bootstrap.json composer dump-autoload --no-plugins --no-scripts"`,
  delete the temporary copy and run `make sync`. This regenerates both root and package manifests.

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
