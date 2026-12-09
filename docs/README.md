# Thesis documentation

From the monorepo root, run `make docs-dev` and open <http://localhost:5174>.
The development command uses Python 3 to watch the inputs used at startup. Changes to package manifests, READMEs, reference file presence, catalog tooling or dependency files restart the server and regenerate the site. VitePress reloads edits to an existing reference, the project guides and the theme.

`make docs` builds the static site in `docs/.vitepress/dist/`.

Set `documentation: new Documentation(icon: 'timer')` (using the package’s Lucide icon) in a package manifest and run `make sync` to add the documentation link to its README.
Keep the installation and a working example in the README. VitePress includes its badges and quick start.
For longer guides, add `docs/reference.md` inside the package. Its sections follow the quick start on the same page.
For a multi-page component reference, put chapters in `docs/chapters/01-topic.md`, numbered in reading order.
Each chapter gets its sidebar label from its first heading and its URL from the filename without the number.
Put walkthroughs in `docs/guides/topic.md`. The Guides sidebar uses the first heading as the title.
The home page and top navigation link to the component index and the first guide.
The site uses the default VitePress theme and builds its search index locally.

GitHub Pages publishes the documentation at <https://thesis-php.dev/>.
The workflow builds with `make docs` and publishes `docs/.vitepress/dist/`.
