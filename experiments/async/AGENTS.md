# Async lab

Use `sh lab` from the repository root. Read README.md and PLAN.md before choosing an experiment.
The editable implementations are complete src trees under variants/. Each variant owns its own copy.
The launcher copies packages and dependencies into an isolated container and replaces four src trees.
Do not edit packages/ for a lab experiment. Keep main, solo, detached and plain as dated controls.
Start a new idea with `sh lab new plain name`. Use a short lowercase name and describe the hypothesis in PLAN.md.
Keep one variable per comparison. Read the relevant package instructions and agents/fibers.md before edits.
An idle HTTP operation can relinquish its worker only at an explicit return boundary outside a shield.
Prove ownership on cancellation, close, spurious readiness and an escaping join. Do not retain the old Fiber.
Run the package suites, then compare the control to itself and to the candidate on the same host.
Keep raw runs in var/async-lab. Copy a selected completed run and its metadata to runs/ alongside a short decision.
Keep the history/ trees and results reproducible. Archive stages have their own variant names and controls.
Do not publish environment secrets, hostnames or unrelated working files with a run.
