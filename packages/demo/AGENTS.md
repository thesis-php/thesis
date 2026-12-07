# Thesis Demo

## Invariants that must not be broken

- Run the same entry point from the monorepo and the installed project. The split ships `app.php`, `public/` and `tls/` through `dist`.
- The demo runs each request handler in a named task. Use the method and path without the query string.
- Bind fixed HTTP and HTTPS ports on all IPv4 interfaces so Docker can forward both.
- HTTP and HTTPS start and stop together. Use the bundled localhost certificate and key.
- Read `public/index.html` once at startup. The delayed route uses an async delay so curl can show waits overlapping.
- Construct the server before entering the group. The group owns startup and shutdown.
  The logger writes the listening address directly to stderr at startup.

## Decisions

- The entry point assembles the application with constructor calls. Rejected: a container, which would hide
  how to wire and start the Thesis components.
- The project installs its Thesis dependencies, including the development tools for tracing and hot reload, from `dev-main` so it shows the APIs on `main`.
