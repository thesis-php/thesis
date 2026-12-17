# Maintaining agent instructions

## Before adding a rule

1. Identify the decision a future agent will need to make. Search for the symbol, operation and
   rejected alternatives. If an agent missed a rule, follow the links from the relevant `AGENTS.md`.
   Fix the link or clarify the wording instead of adding another copy.
2. Edit the relevant section in the same change as the code. Replace obsolete guidance, merge
   duplicates and leave history to Git. Keep plans in `ideas/` and link to README sections for API usage.
3. In [plain English](php.md#reading), say when the rule applies, what to do and why. Keep each
   `Rejected:` with the decision and the reason. Link to detailed measurements. When shortening prose
   or moving a rule, preserve every fact, exception and reason. Keep requirements as strict as before.

## Where a rule belongs

- Keep rules needed for most tasks and links to narrower topics in `AGENTS.md`. A tool-specific
  instruction file can hide it.
- For a task specific to one package or tool, use `agents/<topic>.md` inside that directory.
  Move rules with the code they describe.
  If other packages use that code, link to the owner's rules from each relevant package.
- Put cross-package rules in the root `agents/`. List new shared topics under [Topics](../AGENTS.md#topics).
- State the rule in shared files and the package facts in its manifest and local instructions.
  A shared file (including a Makefile or workflow) may name a package as an example. Never maintain
  a list by hand of packages sharing a manifest property such as the PHP version or `php-64bit`.
  Such lists go stale and create conflicts between parallel sessions.
- Omit what `make fixer` or `make rector` enforces. Explain the reason for a custom rule in the
  `AGENTS.md` beside the rule.

## Keeping files small

- Run `make instructions-check` after changing agent instructions. Both `make check` and CI run it.
  Each `AGENTS.md`, handwritten Markdown topic under `agents/` and source `SKILL.md` under `skills/`
  has a limit of 8 KiB (8192 bytes). Leave room for growth. Cut repetition and replace long examples
  with links to the code, tests or measurements.
- Split a growing file by task. Move a section to its own topic when you can name a task that
  needs it and another that can skip it. Use headings while the file is short. Merge topics that
  readers always need together.
- The check also limits the combined `AGENTS.md` files from the root to each directory to 32 KiB.
  Beyond that, Codex can truncate the local file at startup. Count only ancestors, as in
  `wc -c AGENTS.md packages/async-trace/AGENTS.md`. Topics and skills load separately.
  The generated [package catalog](packages.md) grows with every package and stays outside both limits.

## Links

- Link every file under `agents/` directly from the `AGENTS.md` beside that directory, including
  the generated catalog. A link from another topic or package alone leaves the file hard to find.
  State when to read it. For example, [async-trace](../packages/async-trace/AGENTS.md#topics) links
  schema changes to [the JSONL format](../packages/async-trace/agents/format.md) and timeline changes
  to [Trace Studio](../packages/async-trace/agents/studio.md). The viewer links back to the format
  where it needs the record order.
- `make instructions-check` checks local links and images in `AGENTS.md`, Markdown topics and source
  `SKILL.md` files. It checks paths relative to the source file and `/` paths from the repository root.
  For Markdown targets it also checks `#fragments` against headings and explicit HTML anchors.
  External URLs are skipped so CI works without contacting other sites.

## Before finishing

- Start from each affected `AGENTS.md` with a concrete task. Check that its links lead to the rule
  without knowing the filename. When moving a section, search for the old path and heading and
  update incoming links and anchors, including those in other packages.
- Review the diff and check `git status --short -uall` for new files. Read new topics separately
  because `git diff` omits untracked files.

## Project skills

Edit the [sources](../skills/) in Git. Composer copies them to `.agents/skills/` and links
`.claude/skills` there. A fresh worktree may have no copies, and a Git update can leave old ones.

After changing a skill, run `make run CMD="composer skills:lint skills"` and
`make run CMD="composer skills:update --from=dir"`. Check `make run CMD="composer skills:show"` for
`MOD` or `NEW` beside project skills. Configuration validation alone does not check for stale copies.
