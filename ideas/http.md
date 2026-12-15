# HTTP experiments

## Proxies and request signing

Which proxies or request signers need the exact request-target bytes alongside the RFC 3986 URI?
Test targets that change during parsing and check whether a proxy can forward them faithfully.

## HTTP/2

Try the shared message types with multiplexed streams before extracting a common codec interface.
Derive `:authority` from the URI. Check that a reader can expose trailers after EOF for gRPC
and that cancelling one stream leaves the others usable.

## Deferred: file I/O for static responses

`StaticFiles` currently streams from an open file in the server process. Keep that path as the default.
The [handler documentation](../packages/http-server/README.md#static-files) covers the shipped interface.
Two experiments are parked. Revisit each against the workload it addresses.

- **Slow storage.** Revisit a file worker if disk stalls regularly delay unrelated requests.
  The [two-connection experiment](../packages/http-server/performance.md#moving-the-range-read-to-a-worker)
  measured this effect with an injected read delay. The [runnable prototype](file-worker/probe.php)
  uses one group-owned process and an open/read/close protocol. The worker owns the descriptor across
  atomic replacement. Cancellation drains the outstanding reply before releasing the handle.
  The next useful measurement is concurrent full downloads alongside small GETs on representative storage.
  Measure small-response p99, download throughput and queueing with one worker before considering a
  [pool](parallel.md). Include open and stat latency. The [chunk-size measurements](../packages/http-server/performance.md#one-group-owned-file-worker)
  give a starting point for IPC costs.
- **CPU spent copying hot files.** Revisit native file-to-socket copy if profiling shows significant CPU in
  the response body loop. Start with a plaintext fixed-length 200 or single-range 206 and the existing open
  descriptor. [PHP 8.6 probes](../packages/http-server/performance.md#native-file-to-socket-copy-in-php-86)
  confirmed partial sends and found an ambiguous false return on a full socket. Resolve backpressure,
  timeout and peer-disconnect behavior before enabling this path. Test two readers sharing a descriptor
  at different offsets and compare CPU and throughput with the ordinary writer. TLS, dynamic gzip and
  multipart responses can continue through the streaming writer. Cold file pages can still stall a native copy.
