---
name: test-instructions
description: Replays a past Thesis task to test whether agents follow a project instruction or whether a revision helps.
---

# Test project instructions

1. Pick a historical change that exercises the instruction. Recover the original task and decide in advance
   what observable result would satisfy it. Keep the historical fix and acceptance checks outside the prompt.
2. Prepare an isolated copy of the fix's parent commit with the instructions under test. If dependencies
   or configuration require a later revision, reverse just the fix and its regression test there.
   Remove notes that reveal the solution. Check that the relevant suite passes before the run.
3. Give a fresh agent the original task in that copy without the evaluator's conversation or access to the
   solution. To measure the effect of an instruction, repeat with a fresh agent and a separate copy using
   the previous wording or omitting the instruction. Keep the task, model, settings and starting code identical.
4. Judge each result by the same checks, allowing different implementations. For PHPDoc, check who owns
   the contract and compare its claims with the implementation. For a bug, run the regression test on the
   starting code and the agent's fix. For observable changes, check the README and `[Unreleased]` entry too.
5. Report the base and fix commits, setup edits, instruction revision or patch, prompt, checks and outcomes.
   Separate unaided results from anything achieved after hints. If the outcome is unclear, inspect the tool
   log to distinguish a missed instruction from a misapplied one.
