---
name: package-docs
description: Writes, simplifies, or edits user-facing README documentation for a Thesis PHP package.
---

# Thesis package documentation

Use `packages/exceptionally/README.md` as an example of tone and scale. Choose sections for the package at hand.
Read its AGENTS.md and the relevant README sections first. Check claims about public behaviour against the API and tests.
Before building or previewing the site, read `docs/AGENTS.md` from the monorepo root and follow its commands.
Use a separate worktree with the edits. The developer's server uses port 5174 and the generated directories.

## Writing a guide

- Keep single-page documentation entirely in the package README. Use a package-level `docs/` directory
  only for multi-page documentation, following `docs/README.md`.
  Preserve the generated header. Write the guide in English and wrap its Markdown source at 120 characters.
- Keep lines in fenced code blocks within 72 characters, including indentation and comments.
- Format PHP examples in READMEs using the same rules as package code (`agents/php.md` and `.php-cs-fixer.php`).
- Documentation examples should use all PHP 8.6 features, including partial function application (PFA).
- Leave PHP version and extension requirements to the badges. Omit them from README prose, including statements
  that a package needs no extensions.
- Always put the introduction immediately after the generated header, followed by `## Installation`.
  Place all detailed sections after installation.
- Follow “Descriptions and keywords” in `agents/manifests.md` for the manifest description. `make sync` places it
  under the README title. Start the handwritten introduction with an example or details that build on the description.
- When the reader must choose between companion functions, name them together
  and give the practical difference before discussing their shared behaviour.
- Show one typical call in the introduction. Let the code demonstrate the outcome. If error handling matters,
  a small `try`/`catch` can show it without introducing logging infrastructure or a second example.
- Prefer a short PHP example to a paragraph about how to use an API. Show only the part the reader needs:
  a callback on its own can show its parameters and body. Include setup, invocation or output when it explains the point.
  Reuse classes and variables from earlier examples. Keep related calls in one code block, then explain only what
  the code leaves unclear.
- Name each section in at most three words, such as `Error levels` or `Efficient dispatching`.
  Explain defaults where the reader chooses an option.
  Include implementation details when they explain something the caller must do.
- Put exceptional cases together near the end. State when each case arises and what to do.
  Give fiber safety a brief closing note when it limits use of an otherwise synchronous API.
- Use a GitHub Markdown tip sparingly for optional, actionable advice beside the step where it helps.
  Put `> [!TIP]` on its own line and prefix each line of the advice with `>`. GitHub and VitePress both render it.

## Editing and linking

- Match the scope of the edit. A heading change alters the heading. A link request adds markup to existing words.
  Keep examples intact and avoid adding a sentence just to link a symbol that occurs only in code.
- In a package README, link to another component's documentation with its full, unversioned URL.
  Link directly to the relevant section, for example `https://thesis-php.dev/phpstan/#zero-duration`.
  GitHub and Packagist display the README on their own domains, where a path starting with `/` would lead elsewhere.
  VitePress removes `https://thesis-php.dev` when it renders the link. In a local preview the link
  opens the section on localhost, so you can check both pages together.
- Within the same README, use a heading anchor such as `#installation`. In pages written only for the docs site,
  use a site path such as `/phpstan/#zero-duration`.
- Link named standards and external APIs to their official documentation. Repeat a link when it points readers to
  a specific rule for the task at hand. Leave familiar terms such as JSON, UTF-8 and UTC as plain text.
- Link PHP functions and constants mentioned in prose directly to the PHP Manual. Use language-neutral URLs and inline
  Markdown, for example [`fgets()`](https://www.php.net/fgets) and
  [`E_WARNING`](https://www.php.net/errorfunc.constants#constant.e-warning). Use the same style for relevant classes
  and operators. Leave ordinary terms such as callable as plain text.
