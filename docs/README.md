# Thesis documentation

From the monorepo root, run `make docs` and open <http://localhost:5174>.
VitePress updates the open page when you edit the text of a README, chapter or guide.
The watcher uses Node.js 22.13 or later on the host and restarts the server when it needs to regenerate pages or navigation, for example when you move the README's repository end marker to another line, rename a chapter or guide heading, or add or remove a source file. Changes to package manifests, catalog tooling and dependency files also restart the server.

`make docs-build` builds the static site in `docs/.vitepress/dist/`.

Set `documentation: new Documentation(group: ComponentGroup::Utilities, icon: 'timer')` (using the package’s Lucide icon) in a package manifest and run `make sync` to add the documentation link to its README.
Keep single-page documentation entirely in the package README. VitePress renders it as the component page.
Create a package-level `docs/` directory only when the documentation spans multiple pages.
Keep installation and a working example in the README, and put chapters in `docs/chapters/01-topic.md`,
numbered in reading order.
Each chapter gets its sidebar label from its first heading and its URL from the filename without the number.
Put site-wide walkthroughs in the monorepo's `docs/guides/topic.md`. The Guides sidebar uses the first heading as the title.
The home page and top navigation link to the component index and the first guide.
The site uses the default VitePress theme and builds its search index locally.

GitHub Pages publishes the documentation at <https://thesis-php.dev/>.
The workflow builds with `make docs-build` and publishes `docs/.vitepress/dist/`.

Unversioned component and chapter URLs open the highest stable minor series, for example
`/time/0.4.x/`. Before the first stable release they open `/time/dev/`.
The version selector offers minor series and `dev`.
With `make docs`, unversioned URLs open the working tree under `/<component>/dev/`.

Each minor series uses its highest stable package tag. For that release the site reads the
highest numbered documentation revision, or the release itself until the first revision exists.
For example, `dispatcher/v0.4.0-docs-10` follows `dispatcher/v0.4.0-docs-9`. Once
`dispatcher/v0.4.1` exists it supplies the 0.4.x pages even if another 0.4.0 revision appears.

Run `bin/monorepo release-docs dispatcher` to preview a revision using local tags.
Run `$release-docs dispatcher` to publish the committed README, docs and assets for the latest
stable release of that component. The skill takes an optional release and source commit.
It pushes one immutable monorepo tag when the documentation differs. Pages rebuilds on main.
The original README and chapters of each release are available at its tag on GitHub.

Fetch tags before a local build to include documentation revisions published by others.
