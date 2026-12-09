# Thesis documentation

From the monorepo root, run `make docs-dev` and open <http://localhost:5174>.
The development command uses Python 3 to watch the inputs used at startup. Changes to package manifests, READMEs, reference file presence, catalog tooling or dependency files restart the server and regenerate the site. VitePress reloads edits to an existing reference, the project guides and the theme.

`make docs` builds the static site in `docs/.vitepress/dist/`.

Set `documentation: new Documentation(icon: 'timer')` (using the package’s Lucide icon) in a package manifest and run `make sync` to add the documentation link to its README.
Keep the installation and a working example in the README. VitePress includes its badges and quick start.
For longer guides, add `docs/reference.md` inside the package. Its sections follow the quick start on the same page.
The sidebar lists components and the page outline links to the headings on that page.
The site uses the default VitePress theme and builds its search index locally.

GitHub Pages publishes the documentation at <https://thesis-php.dev/>.
The workflow builds with `make docs` and publishes `docs/.vitepress/dist/`.
