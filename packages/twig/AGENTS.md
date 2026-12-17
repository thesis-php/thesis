# Thesis Twig

## Invariants that must not be broken

- Keep the buffer local to each body. Two requests can read the same loaded template in turn.
- Load the requested template before returning either response so the handler can catch loader and syntax errors.
  Let `Chunks` own the stream and report rendering failures on read.
- Twig can wrap `Cancelled` from a template function in `RuntimeError`. Restore cancellation in both modes
  before the handler sees a template error or `Chunks` translates it into `ReadFailed`.
- Twig 3.18 introduced `TemplateWrapper::stream()`.
- Both response modes use the loaded template name for `Content-Type`. Strip a trailing `.twig` and use
  HTML for missing or unknown extensions. Only `text/*` types get the Twig charset.

## Decisions

- `Renderer` depends on `thesis/http-server` so handlers can return the response directly.
  Keep the standalone `stream()` for callers that only need a body.
- Rejected: deriving the media type from Twig's escaping strategy. HTML and XML can use the same strategy.
  Leave escaping to the environment and header overrides to `Response::withHeader()`.
- With `use_yield` enabled, Twig yields `''` for `{% flush %}`. PHP's `flush()` cannot reach the HTTP body buffer.
  Treat each empty string as a flush until Twig distinguishes the tag from empty interpolations.
  This can produce smaller chunks without changing the HTML.
  Track [thesis#12](https://github.com/thesis-php/thesis/issues/12).
- Rejected: a custom tag and marker would require an extension and changes to templates for every application
  that wants early output.
