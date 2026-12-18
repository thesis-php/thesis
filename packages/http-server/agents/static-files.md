# Static files

File bodies and static responses share the open file and reader in `BodyReader\Internal`.
Cache entries, byte ranges and preconditions belong to `Server\StaticFiles\Internal`.

## File and cache lifetime

- A standalone `StaticFiles` reads the request URI using the router's
  [path decoding rules](routing.md#paths-and-methods). Its `route()` gets the decoded remainder from the router.
- Resolve the configured root and requested file on every request so switching a symlink to a new release takes effect.
- GET takes the length and streams the bytes from the same open file so an atomic replacement cannot mix versions.
  Read every range from that descriptor at its own offset because concurrent readers can share a cached file.
- Pin the descriptor while caching its identity to prevent inode reuse. Bypass the cache in the ctime second
  because two writes can have identical stat fields.

## Validators, ranges and content coding

- Large-file validators must not read the payload. Only immutable deployments with an explicit asset build ID
  can reuse large-file tags across cache lifetimes.
- `EncodeResponse` uses the same file representation for a byte-range GET and its 304, so both use the same validators.
  Preserve `Accept-Ranges` on a static 412 so `EncodeResponse` can return 406 when the request forbids
  the file encoding.
- The codec derives `Content-Length` for a 206 from the body size. Setting that header on the response makes
  framing fail. Multipart streams have no trailers so HTTP/1.0 can use close-delimited framing.
- Arena checks the extension-based types `text/css`, `application/javascript` and `application/json`.
