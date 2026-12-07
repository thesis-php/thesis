# Thesis documentation

From the monorepo root, run `make docs-dev` and open <http://localhost:5174>.
Save the README or its included reference to update the open page. Restart the command after changing a package manifest.

To preview the static build, run `make docs-preview` and open <http://localhost:5173>.
`make docs` builds the static site in `docs/.vitepress/dist/`.

Set `documentation: true` in a package manifest and run `make sync` to add the documentation link to its README.
Keep the installation and a working example in the README. VitePress includes its badges and quick start.
For longer guides, add `docs/reference.md` inside the package. Its sections follow the quick start on the same page.
The sidebar lists components and the page outline links to the headings on that page.
The site uses the default VitePress theme and builds its search index locally.

GitHub Pages publishes the documentation at <https://thesis-php.github.io/thesis/>.
The workflow builds with `make docs DOCS_BASE=/thesis/` and publishes `docs/.vitepress/dist/`.
