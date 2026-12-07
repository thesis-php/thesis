# Thesis documentation

From the monorepo root, run `make docs-preview` and open <http://localhost:5173>.
`make docs` builds the static site in `docs/.vitepress/dist/`.

Set `documentation: true` in a package manifest to publish its README. Each component has one page.
The sidebar lists components and the page outline links to the headings in the README.
The site uses the default VitePress theme and builds its search index locally.

GitHub Pages publishes the documentation at <https://thesis-php.github.io/thesis/>.
The workflow builds with `make docs DOCS_BASE=/thesis/` and includes Trace Studio
at `/thesis/trace/` in the same Pages artifact.
