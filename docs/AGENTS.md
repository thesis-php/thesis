# Documentation site

Port 5174 belongs to the developer. Agents run documentation builds and preview servers in a separate
worktree with a copy of the changes being checked. Both VitePress commands recreate `docs/.generated`,
and release preparation recreates `docs/.releases`, so using another port in the same checkout still
disrupts the running server.
In the agent worktree, run `make docs` to prepare and check the site. For a live preview, run
`docker compose run --rm -p 127.0.0.1:5175:5174 docs npm run dev` and open `http://localhost:5175`.
If 5175 is occupied, choose another free host port. Stop only the preview you started.

Use the monorepo tag of each package as the source of its versioned pages.
Older tags can predate the README regions and still have a readable guide.
Unversioned component and chapter URLs redirect to the same page under the highest stable version, or dev until one exists.
The dev server redirects them to dev.
VitePress watches included Markdown for content edits. The dev server watcher tracks only what page generation uses from those files: their presence, the README guide's starting line and the chapter and guide titles.
Build the workflow revision with all tags. Changed site inputs on main trigger Pages directly. A successful release on main or a maintenance branch dispatches Pages on main to pick up the new tags.
Keep short inline code and its following punctuation together. Longer snippets can wrap in narrow columns.
Keep the code element inline. An inline block lets the browser strand the following comma or period on its own line.
