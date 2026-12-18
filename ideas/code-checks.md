# Candidates for automated code checks

## Package binaries

Derive PHP entry points without extensions from `Manifest::$bin` for PHPStan, Rector and PHP CS Fixer.
Directory scans miss these files. Replace the hardcoded `hot-reload` paths in the tool configs and Makefile.
Check both full runs and `P=<name>` runs, since command-line paths replace configured paths in PHPStan and Rector.

## Line length

- **Report long PHP lines (PHPStan).** Count UTF-8 characters including indentation. Check comments and tests too.
  When a line exceeds the [120-character limit](../agents/php.md#form), report its number and length.
  Use tokens to recognize interpolated strings, heredocs and nowdocs. Allow a literal or URL that cannot wrap.
  An array of several URLs can still wrap between elements. Fenced code blocks in package guides have a separate
  [72-character limit](../skills/package-docs/SKILL.md#writing-a-guide).
- **Wrap and join lines (PHP CS Fixer).** Start with parameter lists, arrays and calls whose arguments
  are already named. Leave argument names to the author. Join simple calls when the whole line fits.
  Preserve comments and literal contents. A change in line count can break tests that use `__LINE__` offsets.
  Update the [AMQP generator](../packages/amqp/codegen/generate.php) if its output would change.
  Check a second pass with the [other fixers](../tools/php-cs-fixer/AGENTS.md), including static call chains.

## PHPStan

- **String offsets.** Report compound assignments such as `$bytes[$index] ^= $mask` when the receiver
  is known to be a string. PHP rejects them at runtime. PHP CS Fixer can introduce them when shortening
  an assignment. Suggest `substr_replace()`. [PHP rules](../agents/php.md#form)
- **Exhaustive enum matches.** Report a `default` arm when the subject has one concrete enum type.
  Naming each case lets PHPStan report a missing arm when the enum grows. Leave the choice of result for each
  case to the author. Keep open types and `match (true)` outside this first check. For `ReplyCode::isHardError()`,
  generate both arms from the [AMQP specification](../packages/amqp/codegen/amqp0-9-1.extended.xml).
  [PHP rules](../agents/php.md)
- **AMQP replies.** When the client constructs an outgoing protocol method, resolve its `noWait`
  argument by parameter and require the constant value `false`, including when passed by position or default.
  The client needs the reply to attribute a broker error to its call. The codec and its protocol fixtures
  must still represent both bit values. [AMQP invariants](../packages/amqp/AGENTS.md)
- **Trait declarations.** Report a trait declaration in project code, including test helpers.
  A source string containing a trait in the monorepo generator tests is valid input data.
  [Class design](../agents/php-objects.md) and [test helpers](../agents/tests.md)
- **Awaitable results.** Check that a public type exposing its result through `await()` implements
  or extends `Awaitable<T>`. Allow inherited implementations and skip internal waiters.
  [API contracts](../agents/php-api.md)
- **Variadic lists.** Flag a missing `@no-named-arguments` when a variadic parameter takes a list,
  as in `awaitSignal()`. Allow options keyed by name. Leave ambiguous cases and changes to the public
  contract to review. [API contracts](../agents/php-api.md)
- **Public exceptions.** Report an empty description on an explicit `@throws` tag in a public API.
  Accept a description on the next line. Leave the meaning and completeness of the contract to review.
  [Exception contracts](../agents/exceptions.md#public-declarations)
- **Captured test variables.** Detect writes through `use (&$called)` when an enclosing arrow function
  or closure captured the variable by value. The test can still see the original value and pass by mistake.
  Account for parameters and locals that shadow the outer variable. [Tests](../agents/tests.md#writing-tests)
- **Fiber suspension.** Flag a value passed to `Fiber::suspend()` in the async runtime. A value that
  references the suspended fiber can keep it alive. Tests can pass values to fibers they drive themselves.
  [Fiber ownership](../agents/fibers.md)
- **Virtual time.** Extend `AsyncClockRule` to [cache-local](../packages/cache-local/AGENTS.md).
  Expiry must follow the loop clock even under virtual time. Check for direct wall-clock reads as well
  as `hrtime()` and `microtime()`.
- **Benchmark warmup.** For a complexity benchmark, look for `#[Warmup(1)]` on the method or its class.
  Otherwise the first data set pays the autoload cost. [Benchmarks](../agents/benchmarks.md)

## PHP CS Fixer and Rector

- **Inline annotations (PHP CS Fixer).** Collapse a local `@var` with one content line.
  Setting `phpdoc_line_span.other` to `single` also collapses the PHPDoc on `define()` for `LOOP`.
  Try narrowing the change to [local annotations](../tools/php-cs-fixer/AGENTS.md#thesislocal_var_phpdoc).
- **Destructor placement (PHP CS Fixer).** Move `__destruct()` to the end of the class, preserving
  the relative order of all other members. Include a class with a private `__clone()` in the fixtures.
  [Class member order](../agents/php-objects.md#functions-methods-and-constructors)
- **Parent directories (Rector).** If this pattern recurs in review, replace a literal parent path such as
  `__DIR__ . '/../../foo'` with `\dirname(__DIR__, 2) . '/foo'`. Count whole leading `..` path segments.
  Preserve the suffix and skip dynamic paths. [PHP rules](../agents/php.md)
