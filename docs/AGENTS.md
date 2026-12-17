# Documentation site

Port 5174 belongs to the developer. Agents run documentation builds and preview servers in a separate
worktree with a copy of the changes being checked. Both VitePress commands recreate `docs/.generated`,
and release preparation recreates `docs/.releases`, so using another port in the same checkout still
disrupts the running server.
Even `make -n docs` and `make -q docs` start the watcher because the recipe begins with `+`.
In the agent worktree, run `make docs-build` to prepare and check the site. For a live preview, run
`docker compose run --rm -p 127.0.0.1:5175:5174 docs npm run dev` and open `http://localhost:5175`.
If 5175 is occupied, choose another free host port. Stop only the preview you started.

Use the monorepo tag of each package as the source of its versioned pages.
Show direct runtime requirements and suggested PHP extensions from the component's own `composer.json` at that revision.
Read dependency purposes from the same revision's generated `docs/dependencies/<package>.json` when present.
Render the Composer excerpt as JSONC. Add a comment above a requirement when its manifest gives a purpose.
Package names link to their guide or Packagist.
Below Dependencies, show Used by for packages with direct runtime dependents in the current monorepo.
Use unversioned guide URLs in Dependencies and Used by so the site selects the version.
For a dependent without a guide, link to its package directory on GitHub.
The component index and sidebar use the package title without the leading “Thesis ”. URLs use the package directory.
Build component pages for minor series and dev only. The version selector uses those same routes.
Older tags can predate the README regions and still have a readable guide.
Unversioned component and chapter URLs redirect to the highest stable minor series, or dev until one exists.
A minor series uses its newest stable release and the greatest positive docs revision of that
release (`<package>/vX.Y.Z-docs-N`), falling back to the release itself.
Compare revision numbers numerically. Relative links use the selected source tag.
The dev server redirects them to dev.
VitePress watches included Markdown for content edits. The dev server watcher tracks only what page generation uses from those files: their presence, the README guide's starting line and the chapter and guide titles.
Build the workflow revision with all tags. Changed site inputs on main trigger Pages directly. A documentation tag push or a successful release dispatches Pages on main.
GitHub reads the tag-push workflow from the tagged commit. For commits that predate that workflow,
the release-docs skill dispatches Pages on main after pushing the tag.
Keep short inline code and its following punctuation together. Longer snippets can wrap in narrow columns.
Keep the code element inline. An inline block lets the browser strand the following comma or period on its own line.
