# tools/php-cs-fixer

The root `.php-cs-fixer.php` config uses these custom PHP CS Fixer rules. The `autoloadDev` setting
in `monorepo.php` loads them under `Thesis\PhpCsFixer\`.

- A test runs the `php-cs-fixer` binary with the real config over `tests/Fixture/*.php.inc` (the input, `-----`,
  the expected output; no separator means the input must stay as is), all fixtures in one run.
  It also runs the expected output, which must not change: `make fixer-check` right after `make fixer` must pass.
  A rule is correct only together with the rules around it, so a fixture is the whole file, not one token.
  `.php.inc` keeps the fixtures away from PHP CS Fixer, Rector and PHPStan.
- The tests run on every PHP version of CI, PHP CS Fixer refuses a version newer than it supports:
  the test passes `--allow-unsupported-php-version=yes`, and the fixtures keep to the syntax of the oldest version.

## Sealed classes

`final_class` delegates to `final_internal_class`. Configure that rule directly so `@phpstan-sealed` parents
can have their named subclasses. An empty `include` covers classes with `@api` as well as `@internal`.
`consider_absent_docblock_as_internal_class` also covers classes without PHPDoc. A file skip would disable
every other rule for the parent class.

## Thesis/static_call_chain

A multiline chain that starts with a static call breaks the line before `::` and before every next operator,
one level deeper than the line of the class.

- Priority `-1`: after `no_space_around_double_colon` (`1`), which joins `Foo\n::create()`, and after
  `method_chaining_indentation` (`0`), so both see `Foo::create()` on one line. `method_chaining_indentation`
  indents from the previous line: given `::create()` on its own line, it moves the next calls and their
  multiline arguments one level too deep, and nothing indents the arguments back. Before `statement_indentation`
  (`-3`), which indents the arguments of the static call from its new line.
  Rejected: our own replacement of `no_space_around_double_colon` that keeps the line break before `::`,
  it runs into exactly that.
- A chain is multiline when any of its operators (`->`, `?->`, `::`) starts a line. The chain is followed through
  calls, property fetches and `[...]`, and ends at a dynamic name. Only a class name starts one: `Foo`, `Foo\Bar`,
  `self`, `static`, `parent`, not `$foo::`, `new Foo()::` or `$foo->bar::`.
- `make fix` runs Rector before PHP CS Fixer: Rector prints a chain it changes as `Foo::create()->...`.

## Thesis/namespace_constant_phpdoc

PHP CS Fixer classifies namespace constants as `other` in `phpdoc_line_span`
(PHP-CS-Fixer/PHP-CS-Fixer#9962). Setting `other` to `multi` would also expand inline annotations.
The custom fixer uses the same multiline formatter for namespace constants, including those with attributes.
Remove it once the upstream fixer handles namespace constants with its `const` setting.

## Thesis/local_var_phpdoc

An unnamed `@var` applies to the variable assigned by the next statement. Match the name after the full type:
a callable type can itself contain named parameters. Keep the name when removing it would make a description
starting with a variable read as the annotated variable instead.

## Thesis/union_types

The built-in order rules can move `null` or sort alphabetically. Use one order for PHP and PHPDoc so a refinement
such as `positive-int` stays in the same position as `int`. Preserve the author's order within each group.
Run after `nullable_type_declaration` and `types_spaces` so native unions have adjacent tokens. In PHPDoc,
let `TypeExpression` visit nested unions so the nullable marker stays on the right type, as in `?callable(): ?T`.
