# thesis/suppressed

## Invariants that must not be broken

- With `add()` the caller chooses the primary failure. With `combine()` the first failure stays primary.
  Keep the original objects and their causes intact.
- Keep direct links in order of first addition. Ignore self-links and duplicates by identity.
  Two callers can choose opposite primary failures for the same pair. Preserve both links.
- A live primary error keeps its suppressed failures alive. The registry must let the collector reclaim
  unreachable cycles. PHP 8.2.36 retained two mutually suppressed exceptions after `gc_collect_cycles()`.
  PHP 8.3.37 collected them, so the package requires PHP 8.3 or later.

## Decisions

- Use one private static `WeakMap` in `Thesis\Suppressed` so independent callers can attach and read failures
  with only the exception object. Each entry holds its values strongly, so their object IDs stay unique.
- Leave traversal to the reader. A flat list would lose which operation failed during which cleanup.
