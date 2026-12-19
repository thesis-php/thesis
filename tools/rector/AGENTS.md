# Monorepo Rector rules

Test each rule through the root config with a second pass.

## API constructors

- PhpStorm applies an `@internal` constructor's tag to promoted properties across source roots.
  Keep public reads available to consumers of an `@api` class, including properties with restricted writes.
  Once PhpStorm fixes this, verify property reads and constructor calls from another source root,
  then remove the wrapper and restore the stock promotion rule.
- Register only the wrapper for traversal. Inject the stock rule and call it for ordinary constructors.
  Running both independently lets a later pass undo the expansion.
- Rejected: `DowngradePropertyPromotionRector`. It expands private properties too, copies defaults to properties
  and turns attributes into comments. Leave ambiguous cases for a manual edit.

## Stringable

PHP adds `\Stringable` implicitly to classes and interfaces that declare `__toString()`.
Check the declaration itself. Without the method, an interface or abstract class can use
`\Stringable` to require it from implementors. Rejected: `RemoveInterfacesRector` would also
remove that requirement from `Thesis\Net\Address`.
