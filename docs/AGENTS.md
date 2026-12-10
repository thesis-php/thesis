# Documentation site

Use the monorepo tag of each package as the source of its versioned pages.
Older tags can predate the README regions and still have a readable guide.
Unversioned component and chapter URLs redirect to the same page under the highest stable version, or dev until one exists.
The dev server redirects them to dev.
VitePress watches included Markdown for content edits. The dev server watcher tracks only what page generation uses from those files: their presence, the README guide's starting line and the chapter and guide titles.
Build the workflow revision with all tags. A maintenance release dispatches the Pages workflow on main.
Keep short inline code and its following punctuation together. Longer snippets can wrap in narrow columns.
Keep the code element inline. An inline block lets the browser strand the following comma or period on its own line.
