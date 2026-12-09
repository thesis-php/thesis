# thesis/source-location

`Location` identifies a place in source code, and `CallSite::immediate()` reads frame 1 of a two-frame trace.
`CallSite::outside()` searches beyond library directories.

## Invariants that must not be broken

- The package runs on PHP 8.4+, the rest of the monorepo on 8.6. The code, tests included, has no syntax or API
  newer than 8.4. PHPStan and Rector take the PHP of the monorepo and miss it, `make test-alone P=source-location`
  on 8.4 and 8.5 catches it. A rule of the 8.5 set of Rector that rewrites the code gets a `RectorSkip`
  in the manifest.
- The tests also run in the package installed alone, where the root of the project is the package, not the monorepo:
  a test takes the root from `InstalledVersions` and the package from `dirname(__DIR__)`, never the root
  by counting directories up.
- Nothing here throws: a location is taken while an error is reported (thesis/formatter) or while a trace is recorded
  (thesis/async), where an exception would change the behaviour it describes. Both call site methods return `null`
  for a missing call. The reflection factories return `null` for internal declarations. A function that warns
  is called under `@` (the third way of `agents/errors.md`): the error handler of the application may turn
  the warning into an exception (`realpath()` of an excluded directory in `CallSite::outside()`).
- The code of `eval()` is located at the line of the outermost `eval()`: its file is "foo.php(7) : eval()'d code",
  a nested `eval()` appends more, so match the entire trailing chain. A marker in a directory name belongs to the path. Take only a positive
  line (`[1-9]\d*`, else `Location::$line` would be 0) and spans a newline in the path (`/s`).
- Directory exclusions match whole path components. The filesystem root excludes every absolute path.
  A directory containing NUL cannot be passed to `realpath()`.
- CallSite preserves PHP frame names, including NUL in anonymous class names. Format them for display in formatter.
- The call-site tests use the root package’s `install_path`, which requires Composer runtime API 2.1 in development.
- `CallSite::outside()` takes `debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $limit)`: the arguments of the frames would hold
  the values of the program alive and cost a copy of each. A frame of the engine (no file) is passed over.
- `(string) Location` has the full path: thesis/formatter writes it into error messages as it did before the package.

## Decisions

- Rejected: PHP 8.2 and 8.3. On both versions a closure frame gives `App\{closure}` without its declaration
  location, so the captured function name would differ. Nobody below 8.4 has asked for the package.
- The name stays `thesis/source-location` with `Thesis\SourceLocation\Location`: the repetition is only in `use`,
  the code reads `Location`, and the monorepo already has `Thesis\Cache\Cache`. Rejected: `thesis/source`
  (too vague: a data source, an event source), `thesis/location` (reads as geolocation, repeats anyway),
  `thesis/backtrace` and `thesis/callsite` (cover `CallSite::immediate()` but not `Location::ofFunction()`).
- Extracted from `Internal\location()` of thesis/formatter and `Location`/`caller()` of thesis/dic, which had
  a greedy pattern anchored at the end and located a nested `eval()` at the inner one. thesis/dic takes this package
  when it moves to the monorepo.
- Keep source paths as recorded. A caller displaying a project-relative path chooses its base directory,
  since a location can come from another process.
- Capture the function, class and location from one frame so tracing a wait takes one backtrace.
