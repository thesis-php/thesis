---
name: release-docs
description: Publishes updated documentation for a released Thesis component when asked to release its documentation.
---

Run from the Thesis monorepo root. Use the named component and the requested documentation
commit and stable release. The defaults are HEAD and the newest stable release (local tags for preview, origin for publication).
Confirm that the examples at the chosen commit apply to that release. If intended documentation
edits are uncommitted, tell the user which files the tag would omit before publishing.

Run `bin/monorepo release-docs COMPONENT` for a local tag. For a requested publication,
run `bin/monorepo release-docs COMPONENT --push` with the maintainer’s Git and GitHub credentials.
Pass an optional second argument `vX.Y.Z` for a specific release and `--commit=REF` for a different source.
Report the tag and commit or the unchanged result. If a push fails, the local tag remains for
retry. On a conflicting revision, fetch the winning tag and inspect its documentation before retrying.
If the tag was pushed and Pages dispatch failed, run
`gh workflow run docs.yaml --repo "$(git remote get-url --push origin)" --ref main`
to retry the build for the same repository.
