# Mutation testing

Before running `make infect`, read [the test rules](tests.md). For CI and reports see [coverage](coverage.md).

- Run `make infect P=<name>` for packages with `mutationTesting` (on by default). Require 100% MSI.
  Add a test for each survivor or simplify redundant code. Once the package reaches 100%,
  set `requireFullMsi: true` in its manifest.
- Ignore a mutant only if no input distinguishes it from the original (often it just runs slower).
  Give the reason above the statement, then add `// @infection-ignore <Mutator>, ...`. This covers
  the whole statement. Inside a loop or `if`, narrow it to the expression where needed, as in
  `/* @infection-ignore LessThan */ $shift < 64`. Infection warns on misspellings and still runs the mutant.
- Check plain functions by hand. Infection has skipped files containing only functions (`src/api.php`,
  `src/Internal/internal.php`) while mutating classes. List mutants with
  `ARGS="--logger-text=var/mutants.txt --log-verbosity=all"`. If a changed function is missing, change a bound,
  flip a sign or drop a statement and verify a test fails. Older runs did mutate functions, hence
  the annotations in `timestamp()` in thesis/time.
- Run packages in parallel only in separate containers. Infection deletes its temporary directory on exit.
  A shared `tmpDir` (formerly `var`) let one run delete another's coverage. Each run uses `--threads=max`.
  Recheck timeouts in isolation because contention can cause a timeout, which counts as a kill.

## Decisions

- Rejected: manifest skips (`InfectionSkip` generated into `infection.json5`). Infection could skip only
  whole methods or lines matched by text across classes. Detecting stale skips required `sync` to find
  the method and line. Since 0.35.10, annotations name mutators beside the reason and leave with the code.
