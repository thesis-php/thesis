---
name: review
description: Reviews a completed task or existing Thesis code, or verifies supplied findings. Fixes only on request.
---

# Review Thesis code and changes

Review without editing by default. If the user supplied findings to check, go straight to **Verify findings**.

If you are the **assigned reviewer**, inspect the supplied scope yourself. Reuse the coordinator's checks
and return findings with the evidence described under **Verify findings**. Leave files untouched,
delegate nothing and stop after reporting to the coordinator.

## Choose the scope from the request

### Completed task

Recover the original requirements and what would satisfy them. Review the entire task, including earlier
commits and any staged, unstaged or new files in scope. Check for missing requirements and regressions
in the surrounding system. Report pre-existing issues only when they affect the change.

For prose, verify claims and links. For PHPDoc, also run `make phpstan P=<name>` for the affected package.
For code, follow the package's checks and run
`make phpstan`, `make fixer-check` and `make rector-check` with `P=<name>` for each affected PHP package.
Run `make test P=<name>` when the package has `tests/`. Testo has no suite without it and fails an empty run.
Check type fixtures with PHPStan. Reuse results for the same code and configuration.
Report any applicable checks you could not run.

### Existing code

Start from the file, symbol or component the user named. Establish its purpose and contracts from the
documentation, callers, implementation and tests. No original task or diff is required. Consider any
issue in scope regardless of when it arose. Choose checks or experiments that resolve specific doubts.

## Independent review

Review directly unless you helped design or implement the code or the user requests a separate reviewer.
In those cases, start a fresh agent with the best available review model and high reasoning effort where
supported. Give the assigned reviewer the scope, applicable rules and any requirements, diff and check
results. Omit the author's reasoning and session history to avoid bias. If a separate reviewer is
unavailable, disclose that and review directly.

## Verify findings

In either scope, examine edge cases, error handling, resource use and performance. Look for misplaced
responsibilities, unnecessary complexity and surprising APIs. Check that tests cover the behaviour
and that the README and PHPDoc agree with the implementation.

Verify each finding against the code, including findings from the user or another reviewer.
Give its location and the evidence for its category.

- **Defect** — give an input or state, the expected behaviour and the wrong result, crash or broken invariant.
- **Rule violation** — cite the written project rule and the line that violates it.
- **Improvement** — describe a concrete drawback, an alternative and the benefit it would bring.
  Leave matters of taste to the author.

Report confirmed defects and rule violations first, in order of impact. Say when none were confirmed.
Explain any rejected findings the user supplied. List improvements separately. They are optional and
never trigger another round. Without a request for fixes, go straight to **Report the outcome**.

## Fix on request

Allow up to four rounds unless the user sets a different limit. The initial review counts as round one,
including when the user supplies its findings. Apply improvements only if the user asks for them.

1. After each round, stop as soon as no confirmed defects or rule violations remain. Ignore previously
   rejected findings unless the reviewer brings new evidence.
2. If issues remain, stop at the round limit or when progress stalls. Examples include repeating the
   same failed fix or alternating between incompatible recommendations.
3. Otherwise, record the current state to isolate this round's fixes. Where applicable, reproduce each
   confirmed defect with a failing test. Fix confirmed defects and rule violations and run the affected checks.
4. Start the next round with a fresh reviewer. Provide the original task or scope, the previous round's
   findings and the diff of that round's fixes. The reviewer may read the whole change and its callers
   for context. Ask them to verify each fix and flag only issues the fixes introduced. Verify their
   findings and return to step 1.

## Report the outcome

If confirmed defects or rule violations remain, lead with **Review incomplete**. State why the review
stopped, how many rounds ran and how many issues remain. List them with locations and evidence.
Defer any commit requested for this task until the issues are resolved or the user explicitly asks
to commit with those issues outstanding.

Report what you fixed, what you rejected and why, checks run and rules or tests added.

Repeated findings point to a gap in the rules or tests. Prefer an existing check or rule. Add one only
if it would catch a concrete future case. Record a rejected approach in the narrowest topic only when
the same choice and reasoning are likely to recur.

## Decisions

- Rejected: review rounds until a review finds nothing. A reviewer always finds something and every fix adds code
  to review, so the loop does not converge.
