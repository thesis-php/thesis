# HTTP/1 performance

## Static file validators and byte ranges

On PHP 8.6 aarch64 in Docker, creating a strong tag by reading a 128 MiB sparse file took about a second
before a HEAD or a 4 KiB suffix GET could finish. The file was on the container's local filesystem.
The current handler reads metadata for large files and seeks directly to the requested bytes.

A loopback TCP probe opened two connections before starting the clock. It sent HEAD or a 4 KiB suffix GET
for the large file on the first, and immediately requested a two-byte file on the second. It stopped the clock
after receiving the complete small response and checked the large response status. In a run of 31 pairs per
method, the first pair took 15.1 ms for HEAD and 11.9 ms for GET. Among the 30 repeats, the median small-response
latencies were 0.29 ms and 0.21 ms respectively (p95 0.43 ms and 0.60 ms). These are local latency measurements;
the first request includes PHP initialization and does not establish cold-disk latency.

Reading 160 distinct 32 KiB files with a 256 KiB content budget increased live PHP heap by about 361 KiB,
including metadata and PHP object overhead. A previously issued opaque tag was evicted and changed on the next HEAD.

### Small responses during a blocking file read

On PHP 8.6 aarch64 in Docker, an independent client process opened two loopback TCP connections.
The first requested the last 4096 bytes of a 4 MiB file. A probe copy of OpenedFile signalled the client
immediately before the payload read and inserted a synchronous delay of 0, 5 or 20 ms there.
On that signal the client timed a GET for a two-byte file on the second connection through receipt of EOF.
Every pair checked both status codes and payloads. Each filesystem had one warm-up block followed by
20 blocks of 25 pairs per delay, with delay order shuffled within each block. Both files were on the same
filesystem. The table gives nearest-rank percentiles over 500 small responses per cell, in milliseconds.

| Filesystem | Delay | Median | p95 | p99 |
| --- | ---: | ---: | ---: | ---: |
| Container overlay | 0 | 0.15 | 0.35 | 0.78 |
| Container overlay | 5 | 6.34 | 9.97 | 14.84 |
| Container overlay | 20 | 24.14 | 29.36 | 33.38 |
| Host share (virtiofs) | 0 | 0.96 | 3.13 | 8.01 |
| Host share (virtiofs) | 5 | 7.86 | 13.63 | 18.91 |
| Host share (virtiofs) | 20 | 26.35 | 33.54 | 38.02 |

A single blocked read delays a request on a different connection. Pacing between reads cannot interrupt
that operation. The injected delay models a storage stall on warm files. The samples are conditioned on
the overlapping request and include scheduler latency, so they do not predict production percentiles or
cold-device latency.

### Moving the range read to a worker

The same two-connection probe compared direct reads with one persistent PHP worker in the same container.
The worker held the immutable fixture open, sought to the requested offset and returned the 4 KiB suffix
over a Unix socket. The server waited for IPC using an asynchronous stream. Path lookup, open and stat
still ran on the event loop. The client used the same read-start signal in both modes. It checked both
status codes and both payloads, including a suffix distinct from the rest of the fixture.
After warm-up, each of 20 blocks shuffled the six mode/delay combinations and ran 25 pairs per combination.

| Filesystem | Injected delay (ms) | Direct p95 / p99 (ms) | Worker p95 / p99 (ms) |
| --- | ---: | ---: | ---: |
| Container overlay | 0 | 0.42 / 0.75 | 0.58 / 1.54 |
| Container overlay | 5 | 8.81 / 21.09 | 0.87 / 6.46 |
| Container overlay | 20 | 29.71 / 33.76 | 1.53 / 5.34 |
| Host share (virtiofs) | 0 | 3.43 / 10.59 | 2.89 / 4.62 |
| Host share (virtiofs) | 5 | 14.00 / 20.09 | 4.24 / 9.01 |
| Host share (virtiofs) | 20 | 34.47 / 42.38 | 7.42 / 13.62 |

A separate run timed the range GET alone, from request write through EOF on an established connection,
with zero injected delay and 500 samples per mode. On overlay the median rose from 0.124 to 0.218 ms
with the worker (p99 from 0.320 to 0.641 ms). On virtiofs the medians were 0.872 and 0.873 ms
(p99 2.259 and 2.698 ms). Offloading isolated overlapping requests from a payload-read stall in this workload.
These measurements leave worker saturation, metadata stalls, descriptor handoff during atomic replacement
and throughput for full downloads open.

### One group-owned file worker

Run `docker compose run --rm php php ideas/file-worker/probe.php` from the repository root.
The [probe](../../ideas/file-worker/probe.php) starts one persistent PHP process with `Process::start()`
and an inherited Unix socket on fd 3. The worker opens the fixture on demand, returns an ID with the
size and inode from that descriptor, and serves offset reads and close commands for the ID.
Two simultaneous handles see their respective versions across atomic replacement. Cancelling a task
during a delayed read drains its reply and closes its handle before the worker is reused.
This bounds protocol complexity but makes cancellation wait for an in-flight filesystem operation.

On PHP 8.6 aarch64, ten alternating timed pairs after warm-up collected a complete 4 MiB local file in
the parent. Each time includes open, transfer and close. The probe compares every byte after stopping
the clock. Worker startup and HTTP transport are outside the timing.

| Chunk | Direct median | Worker median |
| --- | ---: | ---: |
| 4 KiB | 2.04 ms | 19.97 ms |
| 64 KiB | 1.54 ms | 3.54 ms |
| 256 KiB | 1.46 ms | 2.93 ms |

The parent waits for one reply per chunk. Larger chunks amortize the round trip but increase the
amount to drain on cancellation. A stalled worker queues other file operations on that worker.

### Native file-to-socket copy in PHP 8.6

The Linux implementation of `stream_copy_to_stream()` in PHP 8.6.0 can select
[`sendfile(2)`](https://github.com/php/php-src/blob/php-8.6.0/main/io/php_io_copy_linux.c)
for an eligible plain file and socket. A loopback TCP probe copied a 4096-byte range at offset 3
and verified the received bytes. With a nonblocking sender, a small send buffer and a paused reader,
a 4 MiB request returned 156672 bytes in 0.15 ms. The receiver got exactly that count.
A separate full Unix socket test returned false with no progress and no entry in `stream_last_errors()`.
The syscall path was inspected in the source; the tests measured PHP-visible behavior.

A fixed-length file response could use this path after writing the head. Keep the open descriptor,
seek to the reader's own offset before each bounded copy, and retain socket write ownership and deadlines.
A hard error after a partial transfer must close the connection. Determine how to distinguish backpressure
from failure and account for progress on the supported platforms before enabling this optimization.

## Where to resume HTTP/1 performance work

- For writers other than sockets, measure the cancellation scope around each response write. In `ServerConnectionBench` with 512 requests
  and an in-memory writer, bypassing the entire write deadline saved 19.1% of instructions. This
  measures the scope, timer and call together. The heap change in `f39fec8` saved about 1% on the
  same exchange. On PHP 8.6 a synchronous timeout took 1.36 µs, constructing, binding and closing its
  scope took 0.65 µs, and registering and cancelling a timer in isolation took 0.47 µs (warm medians).
- Rejected: starting the write timeout only when the socket watcher waits. A write can already have
  suspended behind another writer or in the pacer. Check a client that stops reading a large response:
  the write must time out while independent clients still receive replies.
- Rejected: holding one pipelined response until the next handler finishes. That handler may wait for
  an action the client takes only after receiving the first response. A failed first write must also
  stop the connection before the second handler runs.
- Rejected: making the buffer return the delimiter position from the fill so the head reader can
  reuse it. A complete buffered head already takes one search. The prototype sped up a 24 KB head
  in memory (22.11 to 20.45 µs), but slowed a head arriving 32 bytes at a time and a fragmented
  TCP request (904 to 836 requests/s). Reconsider if production profiles show large heads dominate.
- For codec experiments see the [HTTP/1 codec decisions](#http1-codec-performance).
  For timer tradeoffs see the [async package decisions](../async/AGENTS.md).

### Keep-alive after the Async migration

The HTTP migration in `e58003c` replaced a cancellation check with an unconditional
`Connection::run()` checkpoint. A keep-alive read with another operation in the shared
deadline queue could then yield again in `SocketDeadlines::read()`. Established connections
reuse their task across requests, and an immediate socket read avoids a readiness wait.
The extra checkpoint ran on that path even when task creation and readiness registration did no work.
In an isolated control, 256 tasks each ran 4096 checkpoints. The median time per
checkpoint fell from 976 ns at `c7694ab` before the Net migration to 724 ns at
`e58003c` with AsyncX. Each revision ran twice in opposite order on the same vCPU.

An instrumented 256-client GET run counted about 300,000 optimistic reads and 514
socket read waits on stock. The single-checkpoint variant counted about 309,000
optimistic reads and 536 waits. The wait counts include the first request on each
connection. These counters explain why faster readiness waits have limited impact
on this workload and show that the optimization keeps the optimistic path in use.

Use the idle reader's checkpoint for a keep-alive socket with an empty buffer. This gives
other tasks a turn before the socket read and keeps the optimistic probe under the shared
deadline. First requests, buffered requests and other readers yield in the head reader.

Against `e55bdf7`, a routed local TCP comparison used PHP 8.6.0 ZTS on Linux x86_64,
CLI OPcache with tracing JIT, and Xdebug and access logging off. Pin one PHP process to one
vCPU and the client to separate vCPUs. Start a fresh server for each sample, warm it for two
seconds and measure for four. Compare in ABBA order. The client checked HTTP status,
Content-Length and the response body. The mix assigned GET, Content-Length POST and
chunked POST to approximately one third of the connections each. Each connection kept one
request outstanding except during the depth-16 pipeline control. Pipeline p99 measures time
to the final reply in the batch.

| Workload | Pairs | Replies/s before → after | Replies/s change | CPU/reply change | p99 change |
| --- | ---: | ---: | ---: | ---: | ---: |
| 256 keep-alive clients, mix | 4 | 54,709 → 57,126 | +5.81% | −5.59% | −10.17% |
| 256 keep-alive clients, GET | 4 | 58,603 → 61,619 | +6.51% | −5.99% | −3.76% |
| 16 clients, depth-16 GET pipeline | 2 | 65,221 → 67,531 | +3.86% | −3.53% | −18.41% |

The percentage changes are paired medians. Throughput rose in three of four pairs for
each 256-client workload and in both pipeline pairs. The ten pairs covered 4.8 million
timed responses.

With one keep-alive GET client, six pairs of four- or five-second samples showed
−2.71% throughput and +2.43% CPU per reply at the paired medians. Throughput fell
in five pairs. The median p99 across samples was 50.5 µs before and 55 µs after.
This is a tradeoff for the concurrent workloads above.

On the migration revision itself, replacing the outer checkpoint with a cancellation
check as a diagnostic changed mixed throughput by +4.4% and −3.4% in two pairs.
The result varied in direction across the two pairs. The current change keeps a yield
before buffered and uncontended reads.

- Rejected the direct `Socket::read()` retest for the mixed load. It keeps the outer
  checkpoint and removes the second checkpoint and optimistic read. Two pairs on current
  Async changed throughput by +5.1% and −4.0%. The earlier two screening pairs also
  split in direction.
- Rejected dropping only the inner checkpoint. Two mixed screening pairs changed
  throughput by −0.8% and +4.1%. In the instrumented GET run almost all exchanges
  took the ordinary read path. Only 1601 of about 294,000 idle reads took the optimistic path.
- Rechecked an exact head match before the prefix check to skip the empty buffer write.
  Two mixed pairs gained 3.2% and 10.3% on the stock scheduler. A preliminary comparison
  lost 0.9%. See the [retest after the scheduling change](#skipping-empty-buffer-writes-on-head-cache-hits).

### Yielding before each HTTP/1 request

Commit `e58003c7` made the connection yield before every request, including a complete head already in
the input buffer. At `43e3aae8`, replacing just that checkpoint with `throwIfCancelled()` kept the
keep-alive read checkpoint and socket pacing. Four pinned PHP workers served 4096 local Arena clients.
Two pairs ran in opposite order, with eight seconds to settle and ten seconds of measurement per run.

| Workload | Throughput change in each pair | Median p99 before and after |
| --- | --- | --- |
| Pipelined, depth 16 | +56.1%, +42.1% | 334.1 to 173.0 ms |
| GET and two POST framings, depth 1 | +18.9%, +0.6% | 50.7 to 28.3 ms |

All 21,748,531 timed responses were 2xx, with zero errors or reconnects. This probe isolates the cost
of the unconditional yield. It does not measure fairness between a busy pipeline and a sparse client.

Four further pairs compared the pre-refactor stack at `18163c3d` with `43e3aae8` plus this change.
Median pipelined throughput was 421.5k and 421.7k replies/s respectively, with p99 of 189 and 169 ms.
On the GET/POST mix, throughput was 169.3k and 166.1k replies/s, with p99 of 71 and 97 ms.
All four pairs had higher GET/POST p99 on the newer stack.

### Batching buffered requests on one connection

The prototypes against `76461b5` processed batches of at most two, four or eight
requests on the original connection task. They skipped a checkpoint only for a
complete buffered head and checked cancellation before consuming it. They yielded
at the batch limit or before waiting for a partial head. Each exchange wrote its
response before the next handler ran.

The local TCP setup used PHP 8.6.0 ZTS on Linux x86_64 with tracing JIT and one pinned
server vCPU. A load generator on separate vCPUs checked status, length and body for
each response. After two seconds of warm-up, each version ran for three seconds
per sample. Two pairs per workload reversed the order. The pipeline-only workload
used 64 clients sending batches of 16. The mixed workload used 32 clients at depth
16 and 32 at depth one. The mixed p99 measures only the depth-one clients.

| Maximum requests per batch | Pipeline-only replies/s change | Mixed total replies/s change | Mixed depth-one p99 before → after |
| ---: | ---: | ---: | ---: |
| 2 | +5.12% | +9.37% | 1.78 → 2.03 ms |
| 4 | +16.67% | +13.54% | 1.78 → 3.17 ms |
| 8 | +17.38% | +27.20% | 1.78 → 5.22 ms |

Throughput changes are paired medians. The p99 columns give the median of each arm.
Reject the batch sizes of four and eight for raising mixed tail latency in both pairs.

Two more ABBA pairs used four-second samples and tracked how much throughput the
depth-one clients received. They repeated the two-request prototype and tried four
requests per connection with a shared Async pacer. The pacer limited skipped
checkpoints across the listener to either four or 16 per tick.

| Prototype | Mixed total replies/s change | Mixed depth-one replies/s change | Mixed depth-one p99 before → after | Pipeline-only replies/s change |
| --- | ---: | ---: | ---: | ---: |
| Two requests per connection | +10.35% | −26.43% | 1.74 → 2.09 ms | — |
| Four requests, four skips per tick | +0.20% | −5.82% | 1.74 → 2.06 ms | −5.45% |
| Four requests, 16 skips per tick | +9.35% | −12.44% | 1.74 → 1.67 ms | −3.52% |

Reject the remaining prototypes. Depth-one throughput fell in both mixed pairs for
each. The pacer also reduced pipeline-only throughput in both pairs at both budgets.

At `2767bb2a` on Docker arm64, 32 clients at depth one shared a PHP worker with 32 at depth 16.
Replacing the checkpoint only before a buffered keep-alive head with a cancellation check raised
pipeline-only throughput by 32% and 51% in two pairs. In the mixed run, depth-one throughput fell
by 80% in both pairs and its median p99 rose from 4.08 to 9.01 ms.

Keeping that checkpoint and omitting its redundant cancellation wake registration in the loop
reduced mixed server CPU per reply by 9.3% at the paired median of four comparisons. Depth-one
p99 fell in every pair and depth-one throughput rose in three. With all 64 clients at depth 16,
CPU per reply fell in four pairs (paired median 2.0%); throughput changed in both directions.
One worker was pinned to one vCPU with PHP 8.6 tracing JIT. Each sample ran for four seconds
after two seconds of warmup. In a separate pipeline run, 894 of 2229 PHP CPU stack samples had
`fwrite()` as the leaf and 153 included `checkpoint()`.

In two more pairs with four workers and 4096 Arena clients, depth-16 throughput rose by 9.9%
and 0.7%. The GET/POST mix changed by −7.7% and +1.9%; its p99 rose in both pairs.
All 21,528,808 timed replies were 2xx with no reconnects or errors. Two further GET/POST pairs
in reverse order lost 5.1% and 14.7% throughput; p99 rose in both. Rejected the change because
all four GET/POST pairs had higher p99, despite the cheaper isolated checkpoint.

A separate prototype kept both checkpoints and skipped scheduling the disconnect probe for a
request with zero body length while the buffer already contained bytes for the next request.
With 64 depth-16 clients, CPU per reply rose 6.7% at the paired median of four trials. In four
more pairs with client CPUs separate from the server, it fell 5.2%. With 32 clients of each depth,
CPU fell 7.3% and 3.6% respectively, but the depth-one throughput gain in the first series did
not repeat. With 4096 Arena clients, pipelined throughput rose 2.6% and 29.0%, while the GET/POST
mix lost 2.0% and 21.2%. Keep the existing probe scheduling on this evidence.

### Skipping empty buffer writes on head cache hits

Retested on `76461b5` with the same PHP setup and TCP response checks. There were
256 keep-alive clients and two interleaved pairs per workload. Each sample ran for
four seconds after two seconds of warm-up. The mix repeated GET, fixed-length POST
or chunked POST on each connection. In the cache-miss control, each client alternated
between two GET query strings that produced the same response.

| Prototype | Mixed replies/s changes | Mixed p99 changes | Cache-miss replies/s changes |
| --- | ---: | ---: | ---: |
| Check for an exact match before the prefix check | −7.05%, +5.29% | +50.30%, −5.63% | +29.74%, +12.65% |
| Check the suffix length inside the prefix match | −0.67%, +2.68% | +8.66%, +5.75% | +19.84%, +27.17% |

Reject both prototypes for the mixed workload. In the cache-miss control, the
empty write cannot be skipped. Repeating the suffix-length comparison with both
classes explicitly loaded changed miss throughput by +14.16% and −3.35% with
tracing JIT, and +15.00% and −2.82% with JIT off. The gains in the first
cache-miss comparison did not hold across these controls.

### Changing the request line on a keep-alive connection

Rejected: reusing parsed fields when only the request line changed. Keep the single cached head
and require an exact match. The prototype saved CPU with stable fields, but made misses more
expensive and retained more memory on every cached connection. We have no production measurements
showing enough additional hits to justify the extra parser logic.

After a whole-head miss, the prototype compared every byte from the first CRLF through the final
delimiter. It parsed the new request line and reused the fields only if the HTTP version matched,
since the version affects framing and persistence. It had to retain the validated Host and effective
scheme to resolve a new path. An earlier absolute target could have a different authority or scheme.

At `a4d23f6b`, one PHP 8.6 worker with tracing JIT and one client ran on separate Docker arm64
vCPUs over TCP loopback. Each of 192 connections kept one request outstanding and used one of
three routed baseline templates in equal proportions. The client checked the status and sum
on every reply. A varying query added an incrementing `id` to the two operands. The six extra
fields were Accept, Accept-Encoding, User-Agent, Origin, Referer and Accept-Language.

Six pairs in ABBA order used fresh workers, a one-second warm-up and two timed seconds per
sample. CPU per reply is the worker's Linux scheduler time divided by the number of checked replies. The TCP
runs covered 5,011,874 replies. A separate six-pair control fed the head reader buffered GETs
in batches of 256, with 98,304 timed heads per sample. Percentages are median paired changes.

| Input | TCP CPU/reply | Pairs using less CPU | Buffered GET CPU/head (µs) | Paired change |
| --- | ---: | ---: | ---: | ---: |
| Vary query, six extra fields | −35.3% | 6/6 | 6.82 → 2.18 | −68.7% |
| Vary query, original fields | −15.7% | 5/6 | 2.99 → 2.14 | −31.7% |
| Vary query and X-Request-Id, six extra fields | −5.7% | 4/6 | 6.85 → 7.73 | +9.8% |
| Repeat the original request | −3.8% | 4/6 | 1.01 → 1.09 | +6.1% |

The six constant fields saved 25–55% CPU per reply across the TCP pairs. The host was noisy.
With a changing request ID the TCP results ranged from −31% to +14%. An earlier four-pair run
before sharing the Host string measured +4.0% on changing IDs and −30.5% on constant fields.
Identical requests in the original Arena mix already hit the whole-head cache. The controls
show no reliable TCP gain for them or for changing IDs.

Sharing the last validated Host string in the prototype reduced the extra live PHP heap per head from 104 to 64
bytes for `localhost:8080` and from 224 to 64 bytes for a 129-byte host. Each sample held 4096
parsed GET heads with the same Host. Distinct hosts can still retain separate strings.

#### How often must the fields match?

Only adjacent requests on the same server connection could benefit. Both heads had to fit in 1 KiB
excluding the final delimiter. A request ID generated by the application did not affect the comparison.
A change to any incoming field, including X-Request-Id, X-Forwarded-For or Content-Length, forced
a full parse.

On the same Docker arm64 setup, the original head reader and prototype ran in one PHP process. Each sample
read 26 buffered batches of 201 GETs with a changing path. Of the 200 transitions per batch,
the indicated fraction repeated all fields. The direct case had Host, User-Agent, Accept and
Accept-Encoding (113 bytes including the request line). On a miss, User-Agent changed. The trusted
proxy case added X-Forwarded-For and X-Forwarded-Proto (167 bytes) and varied the client IP instead.
These are median paired differences in process CPU per request over 24 alternating pairs.

| Field matches | 0% | 5% | 10% | 20% | 50% | 100% |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Direct (µs) | +0.25 | +0.12 | −0.01 | −0.28 | −1.14 | −2.55 |
| Trusted proxy (µs) | +0.13 | +0.01 | −0.17 | −0.58 | −1.74 | −3.73 |

With a unique incoming X-Request-Id on each proxied request, parsing cost 0.17 µs more.
Repeated identical heads changed by less than 0.01 µs. At 20% matches, a service spending
100 µs of CPU per request would save about 0.3–0.6% if all requests followed these patterns.
The prototype broke even at roughly 5–10% matches on these synthetic inputs. Revisit only if
production traffic shows frequent changes to the request line with identical fields on the same
connection and parsing accounts for a substantial share of server CPU.

### Building headers when requests vary

Against `8f6b4fa5`, appending each checked value directly in `Headers` saved a temporary list
and a second loop per field. All name and value checks still run. Over 12 alternating pairs,
the median paired change in CPU per `RequestHead::parse()` was −5.8% for a proxied GET and
−4.5% for a JSON POST. With a 3 KiB Cookie the GET saving was 1.5% and held in only seven pairs.
A GET with only Host skips the constructor because the server removes Host from the fields.

On Docker arm64 with PHP 8.6 tracing JIT, a pinned worker served a routed mix of GET and POST
over loopback TCP. The client ran on a separate vCPU. It varied the path, query, request ID,
forwarded IP and JSON body size, sent a 3 KiB Cookie every eighth request and checked the status,
JSON and request ID of every reply. Warm workers took turns serving each sample. Both series
ran twice with the worker startup order reversed.

| Load | Pairs with lower CPU | Median paired CPU change | Total server CPU / replies, before → after |
| --- | ---: | ---: | ---: |
| 64 connections at saturation, 360 ms per sample | 45/64 | −3.7% | 34.29 → 33.29 µs |
| 16 connections, 5,120 requests scheduled at 10,000/s | 31/48 | −3.4% | 56.43 → 55.31 µs |

The handler did little beyond routing and JSON. Expect a smaller percentage on CPU-heavy handlers.
The p99 varied too much to infer a latency gain. Replacing `strspn()` in `isToken()` with PCRE
on top of this change cost 2.3% more CPU per reply at saturation in 32 pairs.

### Async queue, cancellation and timer checks

The routed baseline handler ran on one pinned PHP 8.6 worker with tracing JIT. A client on a separate
vCPU drove the GET and two POST templates over 192 keep-alive connections at saturation, or scheduled
15,625 GET/s on 16 connections. Each sample measured server CPU per checked reply for three seconds
after one second of warm-up.

- On Linux x86_64 at `758275ef`, queuing a callable `PendingCallback` directly saved a closure.
  Median paired CPU changed by +0.55% on the mix and −0.08% on paced GETs in three pairs.
  Testing for cancellation before checking the shield changed CPU by −0.19% and +0.16% in two pairs.
  Neither justified a change to Async.
- On Docker arm64 at `a4d23f6b`, returning early from `Timers::runDue()` when no timer was due
  skipped the heap compaction check. Across four alternating pairs the median change was −3.56%
  on the mix and +4.93% on paced GETs. The latter ranged from −4.9% to +15.9%.
  Keep the simpler loop until the saving holds at a fixed rate too.
- Looking up the task before the fiber in `checkpoint()` and checking for `Suspension` before
  `Task` in the ready queue saved 3.5% per checkpoint with 128 runnable tasks. On the varying
  GET/POST mix above, adding both changes to the simpler `Headers` constructor raised median
  paired CPU per reply by 0.2% at saturation. Only 15 of 32 pairs improved. Keep the current order.

### CPU profiles of short GET and chunked POST

Profiled `76461b5` on PHP 8.6.0 ZTS with tracing JIT and one pinned Linux x86_64
server vCPU. A process CPU timer (`ITIMER_PROF`) sampled the PHP stack on separate
eight-second localhost runs. There were 256 keep-alive clients with one request
outstanding per client. The routed handler added two query parameters and, on
the POST, read a one-byte chunked body and included its value in the sum.

| PHP frame | GET, 2019 samples | Chunked POST, 2011 samples |
| --- | ---: | ---: |
| `fwrite()` as the leaf | 43.7% | 40.4% |
| `fread()` as the leaf | 5.2% | 4.1% |
| Router, including its handler | 12.2% | 15.6% |
| Whole-body collection, including decoding | — | 5.4% |
| Chunk-size parsing and its callees | — | 1.8% |

The socket frames include system calls. A PHP stack sample cannot split time
spent in a stream function from time spent in the kernel. A/B samples used fresh
processes without the profiler. The client checked status, length and body.

Two four-second pairs per workload compared a plaintext `tryWrite()` using
`stream_socket_sendto()` before falling back to `fwrite()` after a failed or empty
send. GET replies/s rose by 3.98% and 6.02%, and CPU per reply fell by 4.30% and
5.68%. Chunked POST replies/s changed by −3.17% and +10.09%. In two GET/POST
mix pairs, replies/s changed by +0.36% and −5.77%. Median paired CPU per reply
rose by 3.25%, and p99 rose by 10.46% and 7.72%. Reject this write path for the mix.

Skipping size-line substrings when the chunk size has no extensions changed
chunked POST throughput by −4.16% and +5.82%. p99 rose by 6.92% and 2.45%.
Reject the size-line shortcut.

The router profile motivated two query-parser probes. Checking for a percent sign
once before decoding any fields raised mix throughput by 2.71% and 5.68%,
but unique plain queries lost 31.72% and 1.10% in two pairs. The encoded-query
control split direction (+6.11% and −8.87%). Reject this shortcut.

Caching one parsed query object for raw strings up to 64 bytes raised mix throughput
by 8.82% and 3.12%, while unique queries changed by −23.88% and +9.88%. The cache
also extended the lifetime of the first returned object. A variant caching the raw
string and parsed pairs gives each caller a fresh `Query`. In two isolated JIT pairs,
parsing and looking up the same query took 470.2 → 174.6 ns at the arm medians.
Unique queries took 516.5 → 531.7 ns. Each sample did one million parses and
checked the sum of both values.

The TCP confirmation explicitly loaded both variants' `Query` classes and ran
four pairs in two ABBA blocks per workload. Each sample used 256 clients for five seconds
after a two-second warm-up.

| Workload with the parsed-pair cache | Replies/s change | CPU/reply change | p99 change |
| --- | ---: | ---: | ---: |
| Mixed GET and POST, repeated query | −2.01% | +2.23% | +11.19% |
| GET, unique query strings | −5.75% | +6.18% | +8.26% |

These are paired medians across 4.12 million checked replies. The cached variant
lost throughput in three of four pairs for each workload. Reject the worker
cache of parsed pairs.

### Cost of the exchange after reading a GET head

At `76461b5`, 256 keep-alive clients repeatedly requested
`/baseline11?a=1&b=2` over loopback. The server used PHP 8.6.0 with tracing JIT
on one pinned vCPU. Four pairs ran in two ABBA blocks, each sample for four
seconds after a two-second warm-up.

A diagnostic exchange served the first request normally and reused its encoded
response for subsequent requests, refreshing Date every second. It still used
the listener, connection task, head reader, disconnect monitoring, write deadline
and socket writer. Both the first and repeated responses matched the stock bytes
after normalizing Date. Every load client checked status, length and body.

The median rate rose from 61,211 to 81,817 replies/s, CPU per reply fell from
16.48 to 12.34 µs, and p99 fell from 6.58 to 4.69 ms. The median paired CPU
saving was 25.16%, with savings in all four pairs. This measures the combined
cost of constructing and dispatching the request, running the application and
preparing its response for this fixed input.

A separate control constructed the ordinary request and returned a fresh Response
with the same headers and body, bypassing routing, parameter lookup and addition.
It used the normal response encoder and writer. CPU per reply fell by 13.63% at
the paired median and p99 by 15.18%. Three of four pairs improved. Host throughput
varied between blocks, so compare each diagnostic with its own interleaved stock
samples.

Passing the same calculating handler directly to the server isolated routing on
this known endpoint. Across four further pairs it saved 4.63% CPU per reply at
the paired median. Throughput rose by 4.83% and p99 changed by +1.26%. In one
pair the direct handler used more CPU. A general router must also handle
unmatched paths, methods, route context and events.

### Exact route lookup and requests without a body at depth one

At `2767bb2a`, fetching the exact path and method entries with `?? null` saved
17 ns on an isolated exact match (111 to 94 ns). With one pinned worker and
256 keep-alive clients, throughput rose in all four pairs. The paired median
gain was 8% for GET and 6% for a mix of GET, fixed-length POST and chunked POST.
The client checked every status and body.

The gain did not carry over to the other depth-one profiles. With one GET
client, throughput changed by −9.3% and +0.8% in two pairs. With four workers
and 4096 clients on the mixed Arena profile, throughput changed from 225k to
215k and from 222k to 180k replies/s. The corresponding p99 changed from
46.4 to 42.1 ms and from 41.5 to 87.7 ms. Peak server container memory stayed
within 1 MiB of the baseline in each pair. Keep the existing exact lookup.

A separate variant skipped body decoder setup for requests with a known empty
body. With one worker and 256 clients, GET p99 rose in all four pairs and CPU
per GET rose by 4% at the paired median. Mixed throughput changed by +0.4%
and p99 by +19%. Keep the shared request construction path.

### Request body allocation

At `6a9e0e5c` with the local `IncomingBody` refactor, a probe varied when `Request` creates
`Internal\RequestBody` and when it looks up `Content-Type`. All four variants kept the same public
property and passed the empty body and multipart checks. Only `readMultipartForm()` needs the
header to find the boundary. The HTTP/1 decoder already handles `Content-Length`.

On the dedicated Ryzen 7 3700X, one PHP 8.6.0 NTS worker with tracing JIT and a client on a separate
core ran the Arena `/baseline11` calculation over 128 loopback TCP connections at depth one.
GET left the body untouched. POST read one byte of `text/plain` with `readBytes()`. Each of 12 blocks
rotated the four variants, with 0.5 s warm-up and 1.5 s measurement per method and variant.
The client checked status, length and payload on all 8,725,942 measured replies.
Values are median paired changes from lazy allocation with shared headers.

| Change | CPU per GET | GET replies/s | CPU per POST | POST replies/s |
| --- | ---: | ---: | ---: | ---: |
| Always create the body | +2.73% | −2.67% | +0.14% | −0.14% |
| Look up Content-Type when creating the body | +0.57% | −0.59% | +2.62% | −2.54% |
| Both | +3.52% | −3.43% | +1.29% | −1.29% |

Creating the body eagerly used more CPU per GET in 10 of 12 pairs. The lookup alone changed no
work on these GETs, so its small GET delta illustrates run variation. No clear p99 change emerged.
In isolation, creating and dropping a GET request took 267 ns with lazy allocation and 460 ns
with eager allocation. Live PHP heap per request was 256 and 352 bytes respectively, sharing the
URI, headers and ID generator. Reading `$request->body->isClaimed` brought both to 352 bytes
and about 560 ns. Looking up `Content-Type` up front added 45 ns to a one-byte POST in memory.
Sharing `Headers` costs no copy, but retaining the body alone also keeps the headers alive.

### Peer disconnect cancellation

The connection registers a callback on the event loop after the handshake. On Linux epoll,
a plaintext socket waits for read hangup. Idle handlers share the loop and need no second fiber
or periodic disconnect checks.

With 1000 one-hour handlers, median RSS growth from an empty server was 32,896 KiB compared
with 30,828 KiB before disconnect monitoring (`d89b464`). The additional 2068 KiB is about
2.02 MiB total or 2.07 KiB per waiting connection. Each median covers three fresh PHP processes.
The current server with the callback disabled grew by 30,824 KiB. PHP heap growth was 27,523 KiB
with callbacks and 25,727 KiB with callbacks disabled.

Across five cycles of opening and closing 1000 clients, the handler count returned to zero each
time and the PHP heap after cleanup stayed at 4,410,272 bytes. With 1000 idle handlers over
30 seconds, the original and callback servers used 0.04 and 0.05 CPU seconds respectively.

Each server ran the baseline11 GET on the same Linux CPU with PHP 8.6, CLI OPcache on,
Xdebug and access logging off. The load generator used another CPU, validated each response
and checked the waiting handler count after every sample. The rates below are medians of six
interleaved four-second samples per version after warm-up.

| Waiting handlers | Short GET workload | Original (responses/s) | Callback (responses/s) | Change |
| ---: | --- | ---: | ---: | ---: |
| 0 | 64 keep-alive clients | 86,152 | 87,780 | +1.89% |
| 0 | One client, batches of 16 | 74,689 | 73,980 | −0.95% |
| 1000 | 64 keep-alive clients | 83,399 | 81,754 | −1.97% |
| 1000 | One client, batches of 16 | 78,781 | 73,745 | −6.39% |

The pipeline run with 1000 waiting handlers crossed the 5% budget in four-second samples.
Repeating that workload in three ABBA blocks of 12 seconds per sample gave median rates of
76,754 original and 80,638 callback responses/s (+5.06%).

With 1000 waiting handlers, 30 more clients disconnected one at a time. From socket close to
confirmation through a separate HTTP request took 0.13 ms at the median and 5.18 ms at the
maximum on Docker loopback.

#### Earlier monitor with a companion fiber

The earlier implementation watched each socket from a second fiber. On Linux epoll it registered read hangup
once per plaintext connection. With 1000 handlers in a one-hour delay, short GET throughput
was within the 5% budget compared with `d89b464` before disconnect monitoring.

| Waiting handlers | Short GET workload | Original (responses/s) | Event-driven (responses/s) | Change |
| ---: | --- | ---: | ---: | ---: |
| 0 | 64 keep-alive clients | 107,725 | 108,386 | +0.61% |
| 0 | One client, batches of 16 | 95,214 | 96,369 | +1.21% |
| 1000 | 64 keep-alive clients | 109,108 | 108,671 | −0.40% |
| 1000 | One client, batches of 16 | 95,703 | 99,084 | +3.53% |

Each server ran the baseline11 GET on the same Linux CPU with PHP 8.6, CLI OPcache on, Xdebug and
access logging off, and 4096 connection slots. Restore the original async, net and HTTP classes
for the baseline. After warm-up, take six interleaved four-second samples per version and workload.
The load generator on a second CPU checked every response and verified the waiting count after each sample.
With 1000 other handlers waiting, 30 extra clients disconnected one at a time. From closing the client
to confirming the handler had unwound through a separate HTTP request took 0.14 ms at the median
and 0.35 ms at the maximum on this loopback setup.

With 1000 waiting handlers and no short GETs, 60 seconds of wall time cost 0.11 s of process CPU
on the original server and 0.12 s with socket events (0.18% and 0.20% of one core).
Linux reported 69,128 KiB and 95,284 KiB of resident memory respectively, about 25.5 MiB extra
for the event-driven server in this workload. Closing the process holding all 1000 clients and
confirming zero waiting handlers through HTTP took 87 ms.

To isolate that RSS cost, measure the increase from zero to 1000 waiting handlers in a fresh process.
Across three runs per variant the median growth was 30,828 KiB with the disconnect monitor removed,
51,220 KiB with one extra started and suspended plain PHP fiber per connection, 55,268 KiB with a
Thesis daemon awaiting a Deferred, and 57,316 KiB with the full disconnect monitor. The plain fibers
accounted for 19.9 MiB of the 25.9 MiB difference. The last 2.0 MiB includes the live socket wait
and its bookkeeping. These are process RSS deltas, not individual allocation sizes.

#### Earlier disconnect experiments

Against `d89b464`, opening a group and scheduling a disconnect daemon for each socket exchange
reduced short GET throughput from 77.1k to 40.4k responses/s with 64 keep-alive clients.
One client sending batches of 16 requests went from 74.6k to 32.0k responses/s.
Both versions ran the baseline11 GET on Docker loopback with CLI OPcache enabled, Xdebug off and
no access log. Four runs in ABBA order checked every response. Each workload used three one-second
samples after a one-second warm-up per run. The in-memory connection benchmark skips the socket watcher.

A shared 100 ms listener check brought median throughput to 76.6k vs 76.0k responses/s
on `d89b464` with 64 clients, and 59.2k vs 59.7k with batches of 16. Both servers stayed warm
on the same Linux CPU. The load generator ran on another CPU and checked every response.
Each workload alternated eight three-second samples per version after warm-up. Both median throughputs
were within the 5% regression budget. Individual samples varied with Docker host load.

With 1000 handlers in a one-hour `delay()`, a 1 s check interval met the 5% median throughput
budget on both short GET workloads. A 100 ms interval exceeded it.

| Interval | CPU with waiting clients only (% of one core) | 64 keep-alive clients (GET/s) | Batches of 16 (GET/s) |
| --- | ---: | ---: | ---: |
| Original server without checks (`d89b464`) | 0.07% | 61,480 | 69,159 |
| 100 ms | 2.27% | 53,121 (−13.6%) | 62,494 (−9.6%) |
| 1 s | 0.40% | 59,107 (−3.9%) | 66,120 (−4.4%) |

Each server reported 1000 active waiting handlers before measurement and after each load sample.
The connection limit was 4096 so the waiting clients left room for 64 load clients.
Server CPU includes user and kernel time from Linux process counters over 15 s at 100 ticks/s.
For throughput, all three servers used the same CPU and only the server being measured ran.
The load generator used another CPU and checked each response. For each workload and version,
discard the first warm-up and take the median of six interleaved three-second samples.
Docker host load varied across samples, so the percentages describe these medians.

### Server events

Resolving subscriptions with `Dispatcher::for()` when the listener is created leaves nullable dispatchers
on the connection. With no request listeners, Tally counted 28,790,817 instructions for 512 in-memory GETs,
2.1% above the pre-event baseline and 1.5% below the per-request lookup below. This benchmark starts at
Connection and excludes listener setup, TCP acceptance and connection closure events.

Checking `listens()` in Exchange before creating each request event and timing only requests with a
RequestEnded listener raised median time from 5.63 to 5.92 µs per GET with an empty dispatcher
(+5.1% time, 4.8% fewer requests/s) against `f055ebf`. Both versions ran again under the same
ServerConnectionBench protocol described below. Tally counted 28,207,913 vs 29,239,804 instructions
for 512 requests (+3.7%).

Against the server before events (`f055ebf`), always dispatching RequestStarted and RequestEnded to an empty
dispatcher raised the median time per GET from 5.71 to 6.86 µs (+20.2%, or 16.8% fewer requests/s).
ServerConnectionBench processed 512 keep-alive plaintext requests in memory with no router or TCP.
Each revision ran 12 times in six ABBA blocks on PHP 8.6 with CLI OPcache on and JIT and Xdebug off.
Each timed run checked 51,200 responses after warm-up. Tally counted 28,207,913 vs 33,891,932 instructions
for 512 requests (+20.2%). The measurement includes constructing both events and measuring request duration.

Tally on PHP 8.6 aarch64 counted 26,700,443 instructions for 512 plaintext requests on one in-memory connection
without a server context, up from 26,341,755 (+1.36%). Peak memory was 93,320 bytes in both runs.
For 2048 parameterized route matches, instructions rose from 37,275,569 to 38,689,154 (+3.79%) and peak memory rose
from 3528 to 3984 bytes. These counts compare the event implementation with the previous callback implementation.
Passing response status and
completion flags by reference through every exchange instead cost 1.21% more instructions than the callback version.

For 512 in-memory keep-alive GETs to a parameterized route, dispatching RouteMatched unconditionally took
3.42% more instructions with an empty dispatcher (32.55M vs 31.47M) and 0.87% fewer with one listener counting
matches (32.91M vs 33.19M). In 12 alternating timing blocks with CLI OPcache on, the median paired time change
was +5.0% and -1.4% respectively. Timing varied across blocks. Keep the router's listens() check for the empty case.

### Comparing with earlier measurements

- Use `make bench P=http-server` for instruction counts. For TCP, use PHP 8.6 with CLI OPcache
  and Xdebug off. Run base, candidate, candidate, base on the same host, discard warm-up and check
  every response. Match TCP_NODELAY, framing and response headers across servers. A split write
  without TCP_NODELAY introduced about 40 ms of delay in the fragmented-head experiment.
- Against `27496ba`, reusing the last short head on the connection raised the median of a repeated plaintext GET
  from 49.8k to 57.1k responses/s with 64 clients, and lowered median p99 from 2.39 to 2.01 ms.
  Alternating two paths missed on every request (46.5k vs 47.7k). A single client sending 16 identical requests
  per batch went from 64.0k to 73.7k responses/s; median batch p99 was 438 vs 386 µs.
- Earlier TCP comparisons explain the current block sizes. At `4992a57`, 64 KiB string writes
  raised throughput by 71% for a 64 KiB response and 59% for 256 KiB. At `016ed2c`, writing a
  buffered echo with its head gained 24% for 256 bytes and 16% for 4 KiB. When changing either
  path, check a partially received echo whose client waits for the response head before sending the rest.
- From `016ed2c` to `f39fec8`, 64 keep-alive clients with one GET outstanding each went from
  52.3k to 54.5k responses/s on Docker loopback. One client sending 16 requests at once went from
  58.8k to 56.9k; batch p99 went from 421 to 427 µs. A separate run reversed the pipeline result.
  Report throughput for both workloads and label p99 as the time until the last response of a batch.
- The earlier one-process comparison with amphp/http-server 3.4.9 measured 50.8k vs 18.3k
  responses/s on plaintext and 37.4k vs 9.45k on a 4 KiB streaming echo. Both used TCP_NODELAY,
  Date and Content-Length. For a cross-server ranking, rerun the peers together. Workerman and
  Node's HTTP server are open comparisons; the local Amp result covers neither.

### Static file responses

At 32 keep-alive clients rotating through 20 Arena files, reading 16 KiB from a File per write
raised TLS throughput from 8272 to 11,236 responses/s at the medians of six comparisons on PHP 8.6
with tracing JIT and one pinned server vCPU. Median server CPU fell from 121.05 to 89.15 µs per
response, and p99 from 11.12 to 8.33 ms. Plain HTTP rose from 12,581 to 15,219 responses/s.
Small files (at most 8 KiB) had a plaintext p99 of 5.79 vs 5.49 ms. Length and SHA-256 matched
for all 76,800 TLS and 38,400 plaintext responses in the comparison.

A client that stopped reading a 16 MiB response held another 8 KiB of PHP heap with 16 KiB reads.
Rejected: 32 and 64 KiB file reads. They reached 11,938 and 12,354 TLS replies/s, but held another
40–44 or 102–110 KiB per blocked client over the 8 KiB baseline. Small-file TLS p99 reached
8.46 ms with 64 KiB reads, against 6.24 ms with 16 KiB reads. An initial 64 KiB trial ended with
an unexplained client EOF. All 24 samples in the subsequent four-way TLS comparison completed.

#### Slow readers and TCP send queues

The [Arena slow-read run](https://github.com/http-arena/HttpArena/pull/1976#issuecomment-7773297263)
hit the 4 GiB container limit. On the Thesis bench host, a smaller run isolated the extra memory
by letting the same clients finish reading while keeping their connections open.

Build the [Arena entry at 910b368c](https://github.com/vudaltsov/HttpArena/tree/910b368c34e7ece4c56a8d59c1714dd13ee98392/frameworks/thesis-http-server)
with its locked dependencies (`thesis/http-server` at `5ce2d565`).
The test used Linux 7.0 x86_64 and PHP 8.6.0 NTS with tracing JIT, two workers on CPUs 0 and 1,
Docker `--network none --memory=4g --memory-swap=4g --cpus=2`, and the entry's `bash start.sh`.
Base image `php:8.6-nts-trixie@sha256:1b2162e5db69b83db6a8a13a2bc84dc5b84d1ddb7fd597b593cb4c1cbcff47f5`.
The only server instrumentation was a dispatcher counting successful writes and closed connections
and a task sampling memory in each worker. Run the client in a separate cgroup sharing the server's
loopback interface. This keeps the client's receive buffers out of the server's memory figures.

Each fresh connection fetched the same 300 KiB `/static/vendor.js` over HTTP/1.1.
At 64, 128, 256 and 512 clients waiting to read, the server's cgroup v2 `memory.stat` reported
11.5, 23, 46 and 92 MiB in `sock`. Each connection accounted for 184 KiB of socket memory.
At 512 clients, read one byte per second for three seconds, sample, then drain and verify each body
by SHA-256. The fast control read each response immediately. Each row below is a snapshot in MiB.
The PHP column sums `memory_get_usage()` over both workers. The cgroup total includes socket
memory and PHP allocations. The TCP column counts queued bytes from `/proc/net/tcp`.

| 512 connections | PHP heap | TCP send queues | cgroup sock | cgroup memory.current | Writes complete |
| --- | ---: | ---: | ---: | ---: | ---: |
| Fast readers | 17.45 | 0 | 0 | 54.5 | 512 |
| Slow readers | 17.45 | 90 | 92 | 147.5 | 512 |
| Same slow readers after draining | 17.45 | 0 | 0 | 55.3 | 512 |
| Slow, 100 ms write timeout | 17.40 | 90 | 92 | 145.7 | 512 |
| Slow, `tcp_wmem` maximum 32 KiB | 25.65 | 25.25 | 26 | 87.7 | 0 |
| Slow, `tcp_notsent_lowat` 16 KiB | 25.60 | 26.75 | 28 | 88.3 | 0 |

Linux accepted the entire response in 16 KiB writes. By the time the client read three bytes,
about 120 KiB per connection had reached the client's receive queue and 180 KiB remained on the server.
In a separate 35-second run, all 512 connections reached `ConnectionClosed` after the 30-second idle
timeout. All 512 sockets were still in FIN_WAIT1 with 92 MiB charged to the server. Draining released it.

The last two rows changed only the isolated network namespace, one setting at a time
(`net.ipv4.tcp_wmem=4096 16384 32768` or `net.ipv4.tcp_notsent_lowat=16384`).
Both made writes wait and cost about 16 KiB more PHP heap per client. All 512 responses completed
when the clients resumed reading in each run. These controls isolate the cost of queued output.
They do not establish a production limit, the effect on throughput or a passing Arena verdict.

#### TCP_NOTSENT_LOWAT on the listener

The same Arena entry and PHP base image ran with ext-sockets in all variants. The probe changed
only the installed copy of `thesis/net` at `52b5441d`. In `Server::create()` it imported each TCP
listener after `stream_set_blocking()` and set [TCP_NOTSENT_LOWAT](https://docs.kernel.org/networking/ip-sysctl.html)
once. The control skipped both steps. The network namespace kept its default of 4294967295.
Separate IPv4 and IPv6 checks read back the configured value on accepted sockets on both Linux hosts.
On PHP 8.6.0 the [option switch](https://github.com/php/php-src/blob/php-8.6.0/ext/sockets/sockets.c#L2190-L2316)
treated option 25 as `SO_BINDTODEVICE` even at `SOL_TCP`. Passing the threshold as an integer to
`socket_set_option()` raised a `TypeError`. The probe passed `pack('L', $bytes)` to supply the native unsigned value.

In the two-worker slow reader test above, these are the server's MiB after three seconds at 512 clients.
The threshold controls when TCP stops accepting writes. Queued bytes can exceed it.

| Listener threshold | PHP heap | TCP send queues | cgroup sock | cgroup memory.current | cgroup memory.peak |
| --- | ---: | ---: | ---: | ---: | ---: |
| Default | 17.38 | 90 | 92 | 146.0 | 152.3 |
| 4 KiB | 25.57 | 26.75 | 28 | 88.5 | 96.8 |
| 16 KiB | 25.57 | 26.75 | 28 | 88.6 | 96.6 |
| 64 KiB | 24.10 | 32 | 34 | 93.2 | 100.7 |

Each nonzero setting left all 512 writes waiting. All responses passed the size and SHA-256 checks
when the clients resumed reading. A separate Docker run on Linux 7.0 aarch64 kept the 16 KiB case
waiting past the 30-second write timeout. At 35 seconds all 512 writes had failed, all sockets were
in FIN_WAIT1 and the socket charge was still 28 MiB. Each client received 177,664 of 307,200 body
bytes before EOF. The socket charge dropped to zero after draining.

For throughput on the x86_64 host, run one worker on CPU 0 without the observer. Use a fresh
container per setting per round. Run `wrk -t4 -c32 -d4s --latency` on CPUs 3, 4, 6 and 7 after
a one-second warm-up of each URL. The file was the same 300 KiB asset. The short GET was
`/baseline11?a=1&b=1` over HTTP. The four orders in KiB were 0/16/64, 64/16/0, 16/0/64 and
64/0/16, with 0 for the control. The table gives medians. Each RPS change compares runs within
the same round. CPU comes from the server cgroup's `usage_usec` per completed response.

| GET | KiB | RPS | Paired RPS change | CPU (µs) | p99 (ms) |
| --- | ---: | ---: | ---: | ---: | ---: |
| HTTP file | 0 | 2615 | | 382.68 | 13.225 |
| HTTP file | 16 | 2624 | +0.35% | 381.34 | 13.050 |
| HTTP file | 64 | 2606 | −0.39% | 384.06 | 13.315 |
| HTTPS file | 0 | 1624 | | 616.61 | 20.320 |
| HTTPS file | 16 | 1640 | +0.56% | 610.17 | 19.985 |
| HTTPS file | 64 | 1643 | +1.35% | 609.37 | 20.390 |
| Short | 0 | 65,078 | | 15.37 | 0.5055 |
| Short | 16 | 65,210 | +0.22% | 15.34 | 0.5025 |
| Short | 64 | 65,190 | +0.17% | 15.35 | 0.5025 |

Across 3,413,825 timed requests wrk reported no socket errors or non-2xx/3xx responses.
At 16 KiB the server used 39% less memory with slow readers. With fast readers every profile
had runs on both sides of the control, ranging from −1.93% to +1.39% across all pairs at 16 KiB.
This makes 16 KiB worth testing on a real network. Loopback leaves the effect of RTT and the
full Arena connection count open.

At 16 KiB, setting `net.ipv4.tcp_notsent_lowat` in the container's network namespace and setting
`TCP_NOTSENT_LOWAT` on each listener both left 26.75 MiB queued and 28 MiB charged to sockets.
The namespace setting reproduced the result without changing the server or requiring ext-sockets.
The throughput comparison above tested only the listener setting.

#### Aborting a timed-out write

On PHP 8.6.0 and Linux 7.0.14 aarch64 in Docker, write 16 MiB through `SocketDeadlines` to a loopback
peer that stops reading. Give the write 250 ms. Sample the server's send queue in `/proc/net/tcp` after
50 ms and again 50 ms after `WriteFailed`, before the peer reads or closes. For the control, disable
`socket_import_stream` to exercise the ordinary close on the same PHP build.

| Transport | Close on expiry | Before (bytes) | After (bytes) | Server socket after expiry |
| --- | --- | ---: | ---: | --- |
| TCP | Ordinary | 2,506,240 | 2,506,241 | FIN_WAIT1 |
| TCP | Reset | 2,506,240 | 0 | Gone |
| TLS over TCP | Ordinary | 4,166,144 | 4,158,977 | FIN_WAIT1 |
| TLS over TCP | Reset | 4,166,144 | 0 | Gone |

The reset releases the queue of a failed write. The 300 KiB slow-reader case above completed every
write with the default Linux settings, so it never reached this path.

### HTTP Arena H1 Baseline

- Rejected: the raw string writer at `b2e389c` avoided allocating a reader for short
  length-framed responses. With the routed handler on the Xeon,
  the three one-core pairs with a 5 s settle gained 8.72%, 7.64% and 6.84% over stock.
  With a 30 s settle, all six pairs gained throughput and lowered p99. The paired median
  gain was 7.36% on one core and 5.70% on two. Relative to TrueAsync in the same triplets,
  stock and candidate reached 72.02% and 75.80% on one core, 66.15% and 69.92% on two.
  All 23,150,861 replies were 2xx. In all 54 samples the listen queues were empty and
  the workers had accepted all 4096 connections.
- Rejected: sharing one `Headers` object across responses in the baseline example. The small
  gain does not justify moving the content type out of the response constructor and capturing
  it in the handler. With the raw string writer in both arms and 30 s to settle, this gained 1.80%, 1.04% and 1.45% on two cores. The median went
  from 77,632 to 78,919 replies/s. With the original writer and a 5 s settle, the one-core
  gains were 4.96%, 0.11% and 1.53%.

- Check the load generator's open-file limit before comparing servers. On Linux with a soft
  limit of 1024, gcannon 0.10.0 reported the requested 4096 connections and zero errors while
  only about 1020 connections were open. With `ulimit -n 65536`, `ss -Htn state established
  sport = :8080` showed all 4096 connections during each measured run.
- At `7977f38` on a Xeon E3-1230 v6, register GET and POST on the router and run one PHP 8.6
  tracing-JIT process per physical core with `SO_REUSEPORT`. Pin gcannon to two separate physical
  cores. Against HttpArena's true-async-server at `3388e458` with one worker thread per server
  core, the median paired throughput ratio was 74.7% on one core (70.9–74.9%) and 67.7% on two
  (63.0–69.2%). Three pairs ran the three raw templates with 4096 connections, pipeline depth 1,
  a 5 s settle and a 20 s measurement. Median throughput in replies/s was 37,733 vs 50,772
  on one core and 74,051 vs 107,467 on two. All 16,373,023 requests got a 2xx reply.
- Using `$request->query->get()` for both operands and leaving method selection to the router,
  the same Xeon setup gave 72.7% of TrueAsync on one core (70.2–73.9%) and 62.3% on two
  (61.8–63.0%). Median replies/s were 36,265 vs 49,684 and 73,070 vs 116,870 respectively.
  The two-core TrueAsync median rose 8.7% between series while Thesis fell 1.3%.
  These runs paired Thesis with TrueAsync within each series. Isolating handler cost requires
  interleaving the two Thesis handlers.

- Run `examples/http-arena.php` with one PHP process, CLI OPcache on and Xdebug off. Use the same
  handler and listener settings for both revisions. The active connection limit and the TCP listen
  backlog are separate. Set both to 4096 for this profile: the default backlog of 511 overflowed
  when the clients connected together. One run then lost 33 replies across reconnects.
- At `b308384` the Baseline section of HTTP Arena's `scripts/validate.sh` at `3eb74a7` passed its
  13 checks. Its `validate-frag.py` passed all 1047 splits across nine request shapes.
- Use Arena's `requests/get.raw,post_cl.raw,post_chunked.raw` as the three paths in gcannon's
  `--raw` list, in that order. On Docker Desktop Linux arm64 (8 CPUs shared by server and client),
  gcannon 0.8.4 ran on the server's loopback with `-c 4096 -t 4 -p 1 -s 200 --settle 5s -d 20s --json`.
  Across five runs at `b308384`, median throughput was 29,426 replies/s (27,512–32,557).
  Median p99 was 173.6 ms (145.4–231.2). All 2,965,257 requests got a 2xx reply, with no reconnects
  or errors. Compare candidates with interleaved base runs on the same machine.
- Sharing the idle timer across sockets raised throughput from 30,386 to 38,429 replies/s (26.5%)
  and lowered median p99 from 182.2 to 120.9 ms, across four interleaved runs of each version.
  All three request templates returned 2xx with no errors or reconnects.
- Rejected: keeping four parsed heads per connection. In the first 700,000 Baseline requests the single-entry
  cache missed exactly 4096 times, once per connection. The load generator uses different templates across
  connections but keeps sending the same one on each connection in this run.
- Against `0a5923c`, the socket write deadlines and buffered head and body changes together raised the median
  from 36,438 to 41,750 replies/s (+14.6%) and lowered median p99 from 166.0 to 122.3 ms.
  Four interleaved runs per version used the same handler and settings. All 3,340,168 candidate replies
  were 2xx, with no transport errors or reconnects.
- Against `f477ba2`, immediate plaintext writes, smaller keep-alive reads after short requests, and reuse
  of checked fields and encoded response heads raised median throughput from 42,359 to 48,389 replies/s
  (+14.2%). Median p99 fell from 122.4 to 103.8 ms. Across four interleaved runs per version, all
  3,860,555 candidate requests got a 2xx reply with no reconnects or errors. The Baseline validator
  passed all 13 checks and all 1047 fragmentation offsets across nine request shapes.
- On an M1 Pro with eight Docker Desktop arm64 vCPUs, reserve CPUs 4–7 for gcannon. Give the first
  1, 2 or 4 vCPUs to either one Thesis process per vCPU with SO_REUSEPORT or the same number of
  true-async worker threads. With the post-f477ba2 changes, three runs per configuration gave median
  throughput of 45k/90k/199k for Thesis and 72k/131k/344k for true-async. Both Arena handlers passed
  validation. They do different application work on the same inputs, and macOS controls physical core placement.
- At `ab4b259` on the one-vCPU M1 Pro setup above, a constant two-byte GET response through each
  server's API gave 64.2k/83.4k replies/s (Thesis/true-async). Identical query computation gave
  60.8k/77.3k. The stock handlers gave 59.8k/77.1k on GET, 49.3k/76.3k on Content-Length POST
  and 44.9k/75.1k on chunked POST. Use interleaved runs: Thesis chunked ranged from 30.8k to 45.2k.
- Rejected: replacing the keep-alive checkpoint and immediate read with a direct socket read under
  the same idle deadline. A checkpoint with 4096 runnable fibers cost 1.60 µs in isolation, but
  the mixed Arena median fell from 48.9k to 44.0k replies/s across three pairs. Both versions passed
  the Baseline and fragmentation checks.
  At `77310666`, four alternating pairs on four pinned PHP workers with 4096 mixed Arena clients
  still favoured yielding before the read. Direct reads lost 65.3%, 12.2%, 18.1% and 13.3% throughput.
  Control runs ranged from 55k to 150k replies/s. All 5,404,584 timed responses were 2xx.
- On the same one-vCPU mixed workload at `ab4b259`, throwing a preallocated `UnexpectedEof` on
  normal completion of fixed-length and chunked HTTP bodies raised throughput in all three pairs
  (median 49.5k to 58.3k replies/s, p99 101.8 to 87.3 ms). The handler still drained each body.
  Keep this as a diagnostic: callers of a shared exception see its allocation site and the same
  exception object across requests. Disabling exception trace arguments alone gave mixed results.
- Returning null at normal EOF in the request body and reading until null in the handler raised the
  mixed Arena median from 43.8k to 55.0k replies/s in three pairs. The stock runs varied from 28.3k
  to 44.6k, the candidate from 51.6k to 58.6k. Both passed the validator. This measured the request
  body path only, with the old transport and Reader contract.
- With nullable reads throughout the packages, the mixed Arena median rose from 33.9k replies/s
  at `ab4b259` to 46.4k, and median p99 fell from 272.8 to 159.4 ms. Five of six pairs gained
  throughput. Both arms had about 22% relative standard deviation on the working Mac. All replies
  were 2xx with no reconnects or errors, and both arms passed the Arena validators.
- At `21ff928`, three one-vCPU M1 Pro pairs gave Thesis/true-async medians of 58.1k/78.5k replies/s on the mix,
  58.8k/79.5k on GET, 58.9k/78.3k on Content-Length POST and 55.4k/76.1k on chunked POST. The same constant
  two-byte GET response through both APIs still gave 65.6k/87.2k. Include a GET control when measuring POST costs.
- Rejected: passing a known response length of at most 8 KiB directly to `BodyReader::read()` in `Connection::readBody()`
  to skip the buffering check and block-size clamp. In eight alternating in-process rounds, writing a two-byte
  response took 4.3% less time at the median, but a 64 KiB response took 5.0% more. Across three TCP pairs at
  `21ff928`, two lost throughput on GET and two on the Arena mix. The throughput ranges overlapped on both.
- At `7eaf938`, Thesis served 72.9%, 80.7% and 75.2% of true-async throughput in three mixed pairs
  with one server vCPU. Median p99 was 110.9 ms for Thesis and 92.7 ms for true-async.
- Rejected: checking for an exact whole-head match before the cached prefix match to skip writing an empty suffix.
  Against `7eaf938`, all three mixed pairs lost throughput (1.0%, 12.5%, 9.5%) and p99 rose in all three.
- Rejected: trying a keep-alive read before the idle deadline and checkpoint when another socket is waiting,
  then using the usual checkpoint on a miss. Mixed throughput fell in all three pairs (4.9%, 4.5%, 1.7%).
- Rejected: four PHP processes sharing one server vCPU with `SO_REUSEPORT` for the 4096-client mix.
  The worker CPU masks all contained only CPU 0. Two pairs lost 27.7% and 52.7% throughput and one tied
  within 5 replies/s. Candidate throughput varied from 22.7k to 57.2k replies/s on the shared machine.
- At `7eaf938`, a fixed GET through the ordinary server returned the same 66 bytes as a loop that recognized
  only the benchmark request and wrote a prebuilt reply. Both used the same listener, connection fibers,
  socket deadlines and write pacing. With 4096 connections on one server vCPU, the simpler loop was faster
  in six of six pairs: median 66.7k to 90.7k replies/s, p99 94.4 to 77.2 ms. This comparison removes
  request processing, handler dispatch, message construction and response formatting together.
- Rejected: detaching a fully buffered fixed-length request body of up to 8 KiB into a string and bypassing
  the streaming response loop for a small, unread string response. Both paths use one socket write.
  The first three mixed pairs gained 13.8%, 4.6% and 3.6% RPS.
  The repeat changed RPS by −19.3%, −10.7% and +3.2%. Across six pairs the base and candidate medians were
  both 59.0–59.1k replies/s, with p99 of 97.7 and 97.3 ms. See the fixed GET comparison above for the cost
  of the entire HTTP path.
  A response body wrapping the input body can forward its `isBuffered` property. Marking the input buffered
  made that response close the connection after the first of two pipelined POSTs. The base served both.
- Rejected: releasing the connection fiber between requests and spawning a new task when the plaintext socket
  becomes readable. Against `d3043d3`, mixed Arena throughput fell 20–23% in all three pairs. The readiness
  callback also spawned the task outside the listener's scoped values.
- Rejected: processing up to 128 ready connections per worker with a second worker available for a waiting handler.
  Restoring the listener's scoped values fixed the repeated-request probe, but mixed p99 rose in all three pairs
  (median 94.4 to 205.4 ms). Two pairs lost throughput.
- Rejected for throughput: sharing identical short parsed request heads across live connections through weak references.
  Against `d3043d3`, 4096 sockets sending identical GETs used 3.40 MiB less PHP heap. Across nine mixed pairs the
  medians were 56,219 and 56,209 replies/s. Replacing each head with a unique GET cost 7.8% more time per head
  at the paired median. Keep the memory result specific to workloads with many identical requests.
- At `d3043d3` on the one-vCPU Arena mix, PHP 8.6 tracing JIT raised throughput in five of six pairs.
  Use CLI OPcache with `-d opcache.jit=tracing -d opcache.jit_buffer_size=64M` to reproduce this mode.
  Against JIT disabled, median throughput rose from 54,850 to 58,086 replies/s and p99 fell from 106.0 to 103.1 ms.
  Check JIT status in each server process and use the same runtime flags on both arms of a server comparison.
  With tracing JIT enabled for both servers, three fresh pairs gave Thesis 81.8%, 77.7% and 81.6% of true-async RPS.
- Rejected: dropping the next keep-alive read from 2048 to 256 bytes after two reads below 256 bytes.
  The first six JIT-enabled mix pairs showed a small gain, but a third block changed RPS by −3.8%, −2.6% and −0.03%.
  A 1 KiB head after consecutive short heads required two reads instead of one.
- Rejected: returning hot connections to the end of a shared worker queue and checking up to 128 before yielding.
  Against `d3043d3` with tracing JIT, all six mixed pairs gained RPS and reduced p99 (58.7k to 66.8k replies/s,
  108.4 to 81.2 ms at the medians). A connection changed fibers across requests and lost an earlier `onCancel`
  callback at shutdown. Keeping each connection's task and resuming batches of subscribed continuations gained
  only 0.47% in total mixed replies over six pairs, while GET p99 rose from 94.5 to 159.3 ms at the medians.
  The stock server and both candidates installed no further read watchers after the first 10k hot GET exchanges.
- Rejected: parsing and writing in a shared worker while running the handler and its response body in a
  dedicated nested fiber. It preserved connection-scoped cancellation and passed the streaming-body tests.
  Across nine JIT-enabled mixed pairs it handled 1.69% more replies in total. The last pair lost 12.85% RPS
  and raised p99 from 109.4 to 179.7 ms. With 4096 warmed connections sitting idle, RSS was 183 vs 413 MiB.
- Rejected for throughput: storing deadline timestamps and sockets in separate arrays keyed by operation.
  With 4096 outstanding entries it saved 749,728 bytes of PHP heap in a queue control. Mixed Arena throughput
  fell 0.5%, 4.8% and 1.2% across three pairs and median p99 rose from 124.8 to 159.0 ms.
- In a second tracing-JIT comparison of the unchanged stock handler, the three paired percentages of
  true-async throughput were 87.9%, 94.5% and 81.3%. Median RPS was 57,080 vs 67,325 and median p99
  was 145.5 vs 141.1 ms. Both processes ran on the same server vCPU in alternating runs.
- Against `19bdc1d`, chunked POST lost throughput in all six alternating tracing-JIT Arena pairs
  (4096 connections, pipeline depth one). Pairs 1–3 used `6093d1e`; pairs 4–6 used `08254a2`
  after comment formatting and a Composer lock update. In the final three pairs, the median paired
  changes in RPS and p99 were −7.38% and +14.92% for chunked POST, −5.58% and −1.42% for the mix,
  and −6.23% and +8.65% for Content-Length POST. Across all six, the corresponding changes were
  −7.61% and +8.94%, −4.54% and +2.96%, and −4.08% and +4.16%. All 45,188,984 timed replies were 2xx.
  In six one-vCPU in-memory controls, chunked POST took 6.26 vs 6.93 µs of process CPU per request
  at the base and final medians (+10.04% at the paired median). The extra CPU cost persists without sockets.

#### Published entry against the Composer entry

The published Arena entry in [#1878](https://github.com/http-arena/HttpArena/pull/1878)
bundled `3ce5af0b` with two patches. Compare its committed runtime archive and handler with the
locked packages and handler of [#1976](https://github.com/http-arena/HttpArena/pull/1976)
at `63212d09`. On the same Linux arm64 PHP 8.6.0 ZTS with tracing JIT, one worker pinned to a vCPU
served the three Arena baseline templates over loopback. gcannon used two other vCPUs, 192 connections
and pipeline depth one. Four alternating pairs (1 s warmup, 4 s measured) lost 25.4%, 12.5%, 8.7% and
11.9% RPS on the Composer entry. The short local samples establish the direction.

To separate routing and HTTP exchange work from socket scheduling, pass 256 identical raw requests
through one in-memory connection and the Arena router. Warm once, then count native instructions
with Tally's Callgrind and JIT off. The writer counts the 256 HTTP 200 responses. Rounded per request:

| Arena template | Published | Composer |
| --- | ---: | ---: |
| Baseline GET | 136,431 | 144,730 |
| Baseline POST, Content-Length | 146,829 | 163,871 |
| Baseline POST, chunked | 159,628 | 171,618 |
| Pipeline GET | 129,137 | 137,564 |

- In `bd3540ac`, Exchange started rebuilding the application-visible Content-Length on every
  fixed-length request. Computing the same immutable headers once per parsed head saved 6,316
  instructions per repeated fixed-length POST on the Composer entry. The connection can reuse that
  head. Across six local TCP pairs on that POST, the change ranged from −2.9% to +15.1% RPS.
- The same commit moved BodyInput from the connection to each exchange. Reusing it in an isolated
  probe with the minimum body rate disabled saved about 3,330 instructions on each template,
  including GET. A configured rate allowance belongs to the exchange.
- At `b0a18936`, passing the route match through a derived Context added about 1,450–1,600
  instructions per request against its parent. The Arena handlers for these templates do not read
  the match. Bypassing the binding in a diagnostic copy saved about 2,400 instructions on the
  Composer entry. Handlers that read route parameters need the binding.
- Against their respective parents, the body reader refactor in `72f1eb57` added about 3,170
  instructions per chunked POST and 1,380 per fixed-length POST. Lazy request IDs in `fa153e9b`
  added about 730–880 instructions per request on these templates, which never read the ID.

These counts cover the repeated-head exchange. They do not measure the latency tail under a
fixed arrival rate or the cost of a request whose head changes on every read.

With the same Composer handler, local changes to the exchange, request body and shared codecs gave
the following native instructions per HTTP 200. The last row rotates GET, fixed POST and chunked
POST on a single connection so each request misses the last-head cache.

| Template | Published entry | Before fixes | After fixes |
| --- | ---: | ---: | ---: |
| Baseline GET | 136,431 | 144,808 | 136,052 |
| Baseline POST, Content-Length | 146,829 | 163,871 | 152,609 |
| Baseline POST, chunked | 159,628 | 171,645 | 166,354 |
| Pipeline GET | 129,137 | 137,550 | 128,806 |
| Rotating baseline templates | 179,680 | 192,165 | 187,676 |

On loopback, two warmed ZTS workers took turns on the same vCPU. Across 20 alternating pairs of
four-second samples, the median paired change was −8.0% in throughput and +9.1% in worker CPU
time per response. A repeat with the ports exchanged and ten eight-second pairs gave +7.7% and
−7.1% respectively. The paired changes in closed-loop p99 were −1.5% and −2.4%. All 9,170,092
responses were 2xx. The throughput gain depends on the run on this host.

A three-way loopback run used the same port for all workers. Six blocks covered all six orders
of the three versions. Each worker restarted, warmed for three seconds and served the baseline mix
for seven seconds. Median throughput was 38,415 RPS for the published entry, 34,667 before the
fixes and 38,555 after. Within each block the fixed worker gained a median 13.4% against the
unfixed one (five wins in six blocks) and was 1.1% below the published entry (three wins in six).
All 4,594,727 responses were 2xx with zero reconnects or errors.

#### Collecting a buffered chunked POST

The Arena POST sends one two-byte chunk. At `be29b65e`, `readBytes()` passed through
both the transport reader and the chunk decoder twice, once for data and once for EOF.
When the entire chunk and an empty trailer section are buffered, check the plain size line
and the exact terminator at the declared offset before moving the cursor. This saves both
reads and leaves streaming, error reporting and partial input to the existing parser.

On Linux x86_64 in Docker, run `examples/http-arena.php` on one pinned vCPU with PHP 8.6.0
ZTS, CLI OPcache, tracing JIT (128 MiB), `zend.assertions=-1` and `XDEBUG_MODE=off`.
Use wrk 4.2.0 over loopback on three separate vCPUs. The cloud host denied io_uring
to gcannon. Return the Arena raw file from wrk's request callback, one template per
thread for the mix. Check status 200, Content-Length and body on every response.
Use 255 connections, three threads, a two-second warm-up and a five-second measurement
with a fresh server for each sample. Alternate AB and BA. CPU is the change in the
worker's Linux `schedstat` runtime per completed response.

| Workload | Pairs | Replies/s before → after | CPU µs/reply | wrk p99 ms |
| --- | ---: | ---: | ---: | ---: |
| Chunked POST | 8 | 29,037 → 30,428 | 34.32 → 32.80 | 25.23 → 21.87 |
| GET | 4 | 33,717 → 32,862 | 29.54 → 30.39 | 19.90 → 32.77 |
| Content-Length POST | 4 | 31,216 → 29,732 | 31.91 → 33.55 | 17.66 → 22.87 |
| Equal mix | 4 | 27,029 → 30,347 | 36.92 → 32.90 | 40.58 → 20.59 |
| Pipeline, depth 16 | 4 | 36,947 → 42,545 | 26.92 → 23.52 | unavailable |

These are arm medians. All 7,484,586 timed replies passed. Chunked POST gained throughput
in six pairs. The host varied widely even on the controls. Baseline Content-Length POST
ranged from 12.0k to 34.2k replies/s. For the pipeline, repeat `pipeline.raw` 16 times
per write. wrk's corrected histogram reported zero p99 for those batches.

To reduce variation over time, run both versions simultaneously on the same server vCPU.
Pin both wrk processes to one other vCPU. Using two different client vCPUs favoured the
same client by over 20% in all four GET pairs, even after swapping versions.
Use 126 connections per version and swap the ports in ABBA order. Keep the same warm-up,
duration and checks. For pipeline latency only, omit wrk's `stats_correct` call to measure
the time to the last response in each batch. Rates below are per worker sharing one vCPU.

| Workload | Pairs | Replies/s before → after | CPU µs/reply | p99 ms |
| --- | ---: | ---: | ---: | ---: |
| Chunked POST | 8 | 17,051 → 17,954 | 29.47 → 27.90 | 15.63 → 15.39 |
| GET | 4 | 19,576 → 20,397 | 25.49 → 24.68 | 14.36 → 15.43 |
| Content-Length POST | 4 | 17,615 → 17,307 | 28.36 → 28.63 | 31.92 → 32.79 |
| Equal mix | 4 | 17,926 → 18,500 | 27.91 → 27.05 | 15.20 → 14.95 |
| Pipeline, depth 16 | 4 | 23,517 → 23,776 | 21.21 → 21.01 | 125.58 → 124.61 |

All 4,605,718 replies passed. Chunked POST gained 4.41–8.19% in all eight pairs,
with paired medians of +6.46% throughput and −5.63% CPU. Its p99 rose in two pairs.
Content-Length POST lost 1.60% at the paired median. Both series loaded the three
changed classes before starting the server to check their source paths.

Repeating both POSTs with normal class loading gave these medians over eight simultaneous
pairs each. All 2,897,977 replies passed. The chunked request was Arena's `post_chunked.raw`
with `a=13&b=42`, a single chunk containing `20` and an expected body of `75`.

| POST | Replies/s before → after | CPU µs/reply | p99 ms | Paired throughput change |
| --- | ---: | ---: | ---: | ---: |
| Chunked | 17,639 → 18,649 | 28.49 → 26.86 | 15.89 → 15.29 | +6.15% |
| Content-Length | 17,926 → 17,641 | 28.00 → 28.32 | 16.54 → 14.85 | −0.46% |

Chunked POST improved throughput and CPU in all eight pairs. The throughput changes
were +6.66%, +7.42%, +4.78%, +8.27%, +6.13%, +3.95%, +6.18% and +2.27%.
Content-Length POST gained throughput in four pairs. Its paired CPU change was +0.41%.

Run `make bench P=http-server ARGS=--filter=benchChunkedPost` with the same benchmark
on both revisions. For 512 requests on one in-memory connection, Tally counted
73.13M → 67.73M instructions (−7.39%) and 93,392 bytes of peak memory in both runs.
The plaintext GET control changed by +0.06%. A temporary copy of the POST benchmark
with Content-Length framing changed by +0.34%.

#### Experiments with the corrected router handler on the Xeon

- The measured variant used the raw string handoff at `e99888a`, shared
  response headers and an explicit HEAD route. With the original 5 s settle and 20 s measurement,
  its median share of TrueAsync was 73.67% on one core and 68.56% on two, up 0.99 and 6.25
  percentage points from the corrected-handler starting point. Median throughput was 37,846
  vs 51,369 and 79,572 vs 115,558 replies/s. These shares are medians of three paired ratios.
  Every one of the 17,005,449 requests got a 2xx reply with no errors or reconnects.
  The one-core Thesis listener still had 1407–1471 connections queued at 6 s, and none at 21 s.

- Rejected: combining the server's decoded-byte budget and failure tracking with the chunk
  decoder. Early one-core tests of a prototype gained 1.77% at the median. The final version
  on top of the raw writer and shared headers lost 0.50%, 1.22% and 1.08% on two warmed cores.
  All 14,052,315 requests in the two-core three-way trial got 2xx.
- With the routed `baseline11` handler on one physical Xeon core, disabling Zend GC changed
  throughput by −4.2%, −4.0% and +1.1% in three pairs. With GC enabled, PHP reported 8–9
  collections, zero collected cycles and 0.10–0.13 s of collector time in 26.4 s. Keep GC enabled.
- Removing Xdebug from the project PHP image, compared with loading it with `XDEBUG_MODE=off`,
  changed one-core throughput by −0.7%, −2.4% and −1.6%. Tracing JIT was active in both.
  Median p99 was 118.8 ms with the extension loaded and 122.0 ms without it.
- Replacing tracing JIT with function JIT lost 18.8–21.8% in three one-core corrected-handler
  pairs on the Xeon. Increasing the default 2 MiB native fiber stack by one 4 KiB page to
  change its memory layout changed throughput by −2.6%, +3.1% and −4.1%.
- During the stock one-core run, 4096 established TCP connections included 1631 sockets still
  on the listen queue at 5 s and 591 at 10 s. The queue was empty at 20 s. For a steady-state
  comparison, check the sum of listener receive queues as well as the established count.
- Debian's Sury PHP 8.6.0 NTS CLI with tracing JIT reached 36,538 replies/s against 36,634
  for the project ZTS image on one Xeon core. Paired changes were −3.3%, −0.3% and +1.8%.
  Median p99 was 118.8 ms for both. The builds also differ in packaging and compiler settings.
- Reuse an empty immutable Query as the prototype for parsed pairs. Reading both parameters of
  the seven-byte query `a=4&b=2` took 552 ns against 611 ns in six tracing-JIT pairs. All six improved.
  Parsing 187 pairs took 30.52 vs 30.56 µs. For an empty query, cloning the empty prototype took
  a routed GET from 5.37 to 5.17 µs in six in-memory pairs. Each result keeps its own identity
  and can be released after the request, including when used as a WeakMap key.
- Rejected: caching Query by URI in a WeakMap. It saved about 11% CPU on repeated GET and POST
  but cost 7.8% on unique short queries. Across 256 idle connections a cacheable 747-byte query
  with 187 pairs retained another 14.84 MiB. The prototype retains only an empty query.
- Rejected for the short Arena query: changing `Query` from a list of pairs to a packed list
  of alternating names and values. Longer query controls improved 13–19%, but parsing the
  nine-byte query and looking up both fields took 651 ns with pairs and 716 ns with the packed
  list at the medians. Reusing the pair from `explode()` and checking for a percent sign before
  decoding also gave mixed results across five local JIT pairs. Neither reached the TCP trials.
- Retesting only the write side of the earlier buffered-body experiment on the Xeon, a small
  fixed-length `InMemory` took one direct read and one write. The normal path already writes
  once. Against the corrected router handler, three one-core mixed pairs changed throughput
  by −0.59%, −0.05% and +4.37%. All 4,390,342 requests received 2xx. Keep the normal write path.
- Rejected for now: a new buffer operation to replace the contents and reset the cursor after
  a cached request head. Replacing the contents with the suffix saved 25 ns per short exchange
  in a local handoff control. Keeping the whole wire string and setting an offset saved about
  60 ns, but retained 4 MiB more across 4096 idle connections with long cached heads.
- Sampling the corrected handler on one Xeon core attributed about two thirds of process CPU
  to userspace. The stock process retired 0.74 instructions per cycle; no single sampled symbol
  accounted for 3% of cycles. In a separate local two-clock-read control, replacing `Instant`
  allocations with integers saved 154 ns per pair of reads, including one queued timestamp.
  This does not establish a throughput gain large enough to change the cross-package clock API.
- Rejected: keeping one `Exchange` per connection and clearing its head, decoder and response
  state before the next request. With raw string response handoff in both arms, three of six
  local routed-mix CPU pairs improved; the median reduction was 0.36%.
- A local TCP probe sampled one contended read in 127 without consuming bytes. At 4096 clients
  only 109 of 4000 samples found bytes before the keep-alive checkpoint, against 4000 afterwards.
  At 64 clients, 166 of 3000 were ready before it and 2895 afterwards. An extra read before
  yielding would usually add a syscall on this workload.
- Adapting the packed checkpoint queue to preserve the current read observer's deferred wakes
  passed the async suite. With 4096 fibers, the local CPU control saved about 0.07 µs per
  checkpoint at the paired median. Two of six pairs regressed. Keep the existing queue.
- Calling the privately owned chunk decoder's payload method directly from the server wrapper
  saved 0.8% CPU on the local chunked-only workload but cost 1.6% on the mix. It also required
  access to a protected method. Keep the public reader contract between those objects.

### HTTP Arena Async Delay memory

At `f09c601` on PHP 8.6.0 CLI Alpine (arm64, ZTS, CLI OPcache), the default 128 MiB PHP limit
exhausted a worker's heap in two runs with four workers and 32,000 configured connections.
In a 10 s run with a 320 MiB limit per worker, all 1,166,430 responses were 2xx and the workers'
PHP allocator peaks were 172–182 MiB. These peaks depend on how many connections each worker serves.

A separate one-worker probe first read a response on every connection and kept all sockets open.
At 1,024, 2,048, 4,096 and 8,000 idle connections, live PHP allocations were 30, 59, 117 and 224 MiB.
Putting all 8,000 handlers to sleep at once raised live allocations by another 3.8 MiB.
After disconnecting all clients, live allocations returned to 11.2 MiB in each of two cycles.
The allocator still held 234–236 MiB. A control on the same PHP build measured about 800 bytes
to create a bare fiber and another 16,400 bytes to start and suspend it, per fiber.
The HTTP listener starts a task for each accepted connection and keeps it across keep-alive requests.

Release the completed head and discard consumed input bytes before the keep-alive wait. In two ABBA
pairs with 1000 TCP clients after two GETs each, the live PHP heap fell by 4.06 MiB for a 1024-byte
Cookie and 9.44 MiB for a 4000-byte Cookie. A 100-byte Cookie fit the existing head cache and showed
no material difference. Six in-memory timing pairs had mixed results on GET, POST and long headers.

Rejected: creating BodyInput only after the first request with a body. This saved 112 bytes per
connection after GET and nothing after POST. It also required the exchange to handle a missing input
in body limits and request construction. The six-pair mixed timing control showed no consistent gain.

With a single accept loop, the listener can use its active connection count and wait only when
it reaches capacity. Removing the semaphore permit and its release closure saved 461–465 bytes per
idle connection in a 1000-client TCP probe.
In six pairs with 10,000 single-request TCP connections per arm after warm-up, the median paired
server CPU per request fell by 3.86% at a limit of one and by 5.00% at a limit of 2048.
Five of six pairs improved for each limit.

The exchange reads the remaining connection capacity directly before committing the response.
Removing the closure that previously read it saved 408 bytes of live PHP heap per idle connection
after a GET at 64, 1024 and 2048 connections. In six alternating pairs with one pinned vCPU,
the in-memory GET control took 5.08 vs 5.02 µs of CPU per request at the medians. Two pairs slowed down.

Pass the connection context alongside the handler. Adapting the handler with a bound closure kept
784 extra bytes per idle connection on loopback at 16, 256 and 1024 connections. An invokable adapter
saved 704 bytes but still allocated an object per connection. In six rotated trials with 64 TCP
clients, combined client and server CPU medians for the closure, direct call and adapter were
12.73, 12.33 and 12.35 µs per request. The timing varied across runs.

The response writer keeps the Unix second of its cached head. With 4096 warmed writers on PHP 8.6
and CLI OPcache, retaining the integer saved 1.38 MiB of live PHP memory against retaining the wall
clock's DateTimeImmutable. In four pairs (ABBA twice), each process encoded the same fixed-length GET
response 100 times per writer. Median time per encode fell from 584 to 534 ns. Both arms formatted
Date with gmdate. The probe excludes sockets, handlers and the event loop.

### Combined keep-alive measurements

On Docker loopback, one worker held 4096 connections open after two checked GETs on each.
Comparing `b2595f9` with `5983b2a` in ABBA order, live PHP heap fell from 120.4 to 112.9 MiB with
a roughly 100-byte cookie, and from 151.0 to 105.9 MiB with a roughly 4000-byte cookie. Each client
sent its own cookie. These measurements include the parser, connection tasks, listener and sockets.

For `/delay/10`, four interleaved pairs at `b2595f9` and `c7ab305` used one pinned PHP server vCPU,
8000 connections, eight seconds to settle and ten seconds of measurement. Peak process RSS fell in
every pair, with medians of 321.7 and 274.9 MiB. Throughput changed by +16.1%, +3.6%, −23.0% and
−6.8%. Median p99 was 249 vs 255 ms. All 3,189,377 replies were 2xx with zero reconnects.

Rejected: trying a socket read before opening the body idle timeout. With 16 KiB waiting and
256-byte reads, normal reads yielded to another task after 4096 bytes. The immediate reads bypassed
the socket pacer and consumed all 16 KiB before yielding, delaying cancellation. They also succeeded
with a zero idle timeout where the normal path returned 408.

Rejected: sharing a length-framed response head through a weak reference to the previous writer.
It saved 2.12 MiB across 4096 idle connections with identical responses and nothing with unique
response fields. Looking up the shared head before encoding lost throughput in five of six TCP
pairs on the GET/POST mix. Reusing just the encoded bytes saved 0.44 MiB on identical responses.

### Four-worker HTTP Arena comparison

The table compares the HTTP package at `b2595f9` and `47857e5` on Docker Desktop arm64.
Four PHP 8.6 ZTS workers with tracing JIT each had one pinned vCPU. The gcannon client had
four other vCPUs and used the Arena request templates over loopback. After warmup each run
settled for eight seconds and measured for ten. Each cell shows the baseline and final medians.
Memory is the highest sampled Docker stats reading for the server container in each run.

| Workload | Connections | Pairs | Replies/s before → after | p99 before → after (ms) | Container peak before → after (MiB) |
| --- | ---: | ---: | ---: | ---: | ---: |
| Async Delay | 32,000 | 4 | 169,934 → 179,536 | 278.6 → 223.9 | 1571.8 → 1409.0 |
| Baseline (GET and both POST framings) | 4096 | 4 | 221,625 → 235,966 | 31.6 → 38.0 | 306.2 → 290.0 |
| JSON Compressed (25, 40 and 50 items) | 4096 | 4 | 32,340 → 38,737 | 2061.4 → 1731.4 | 190.1 → 182.4 |
| Pipelined (depth 16) | 4096 | 2 | 468,523 → 516,695 | 170.0 → 147.7 | 305.7 → 279.2 |

Container memory fell in all 14 pairs. On the Baseline mix, throughput rose in three of four
pairs and p99 improved in two. On the other workloads throughput rose and p99 fell in every
pair. Every reply was 2xx and gcannon reported zero connection, read or timeout errors.
JSON Compressed reopened each connection after 25 requests. The other workloads had zero
reconnects. The official Arena host uses different hardware and a different worker count.

### Where the latency-1m tail starts

At `3ce5af0b`, the [Arena run](https://github.com/http-arena/HttpArena/pull/1878#issuecomment-7535546297)
delivered 996,633 replies/s. Median latency was 366 µs, p90 was 1.07 ms and p99 was 439 ms. The
generator reported up to 867 ms of schedule lag. zrk 2.3.0 measures from the intended send time on
each connection. A late reply can therefore delay the measurement of later requests on that connection
before they reach the server. With 1024 connections and one outstanding request each, the mean time
actually in flight was at most about 1.03 ms at that rate. The measured mean was 9.71 ms.

On an Apple M1 Pro in Docker Desktop, two vCPUs ran the server and four separate vCPUs ran zrk 2.3.0.
Both entries answered the Arena GET on loopback with 1024 keep-alive connections. Bootgly used the
Arena 1.4.4 kit with its tracing JIT buffer set to 128 MiB: PHP disables JIT with its 256 MiB setting
on arm64. Each offered rate ran for 20 seconds. A separate observer on another vCPU paired kernel
timestamps of GETs and responses for a sample of client ports. These are two distributions over
different populations. The TCP sample excluded seven invalid timestamp pairs out of 464,836.

| Offered GET/s | Thesis zrk p99 | Thesis TCP p99 | Bootgly zrk p99 | Bootgly TCP p99 |
| ---: | ---: | ---: | ---: | ---: |
| 40,000 | 89 ms | 12.6 ms | 12 ms | 2.6 ms |
| 60,000 | 167 ms | 11.1 ms | 58 ms | 7.9 ms |
| 70,000 | 106 ms | 14.7 ms | 28 ms | 6.3 ms |
| 80,000 | 276 ms | 15.3 ms | 27 ms | 6.0 ms |
| 100,000 | 300 ms | 16.2 ms | 199 ms | 9.3 ms |

The tail varied between runs below 80,000 GET/s. Without the observer, at 60,000 GET/s Thesis
recorded 23 ms and Bootgly 80 ms. At 80,000 GET/s Thesis recorded 259 ms and Bootgly 102 ms.
In the two 80,000 GET/s runs the Thesis workers each used 91–95% of a vCPU. With four workers
and four server vCPUs the unobserved 80,000 GET/s run reached p99 of 26 ms. Two shorter repeats
recorded 37 and 132 ms with two workers and 11 and 363 ms with four. Adding CPU did not reliably
remove the tail. The generator kept the same four vCPUs throughout. In the two-worker repeats,
the 1024 connections split 515/509 and 503/521. Both workers were busy.
The official runner has a different CPU, 64 workers and no published per-worker timings.

#### CPU profile at 75,000 GET/s on M1 Pro

Using the same two server vCPUs and 1024 connections as above, alternate the entries in ABBA order
at 75,000 GET/s for 15 s each. The four uninstrumented runs served 74.2k–74.7k replies/s without
errors. The cgroup CPU time divided by completed requests averaged:

| Entry | User µs/reply | Kernel µs/reply | Total µs/reply |
| --- | ---: | ---: | ---: |
| Thesis | 16.81 | 7.26 | 24.07 |
| Bootgly | 11.25 | 11.85 | 23.11 |

Two separate runs per entry with tracing JIT enabled used Excimer 1.2.8 with a 4 ms CPU-time
period in each active HTTP worker. Of 12,390 recorded Thesis samples, the leaf PHP frame was
`Socket::send` in 20.2%, `Socket::readAvailable` in 13.5%, and either the `WatchedStream`
constructor or its `update()` in 8.6%. Constructor samples came through `Socket::read()` waiting
for readability. Update samples came through `Streams::flush()`. Of 9805 Bootgly samples, 35.2%
ended in `Select::loop`, 24.6% in `Packages::writing` and 14.3% in the HTTP encoder.
These are PHP stack samples at VM interrupt points. Time in a native operation can appear in its caller.

In a separate Thesis run a libc counter observed 1,091,284 successful epoll additions and as many
removals over the worker lifetimes, including startup and shutdown, for 1,122,449 replies.
That is about 0.97 add/remove pairs per reply.

#### Reusing the read registration across a checkpoint

A prototype kept a read-only registration with no waiters for one additional non-blocking poll.
This lets the fiber reach its next read after the keep-alive checkpoint and reuse the registration.
Before a blocking poll or on return from the loop, it flushed the pending updates as usual.

On the same M1 Pro setup at 75,000 GET/s, separate instrumented runs counted 0.910 epoll add/remove
pairs per reply on the baseline and 0.017 on the prototype. Neither run made an epoll modification.
Four pairs without the counter (ABBA then BAAB, 15 seconds per run) gave these medians:

| Measurement | Baseline | Prototype |
| --- | ---: | ---: |
| CPU per reply | 22.65 µs | 21.65 µs |
| Kernel CPU per reply | 7.23 µs | 5.93 µs |
| User CPU per reply | 15.43 µs | 15.72 µs |
| Scheduled p99 | 77.0 ms | 21.4 ms |
| Completed replies/s | 74,669 | 74,695 |

CPU per reply fell in all four pairs. Scheduled p99 fell in three pairs and rose from 44.9 to
92.1 ms in the other. All measured requests returned 2xx. The prototype passed the async and
HTTP suites on Linux. This experiment covered a plaintext keep-alive GET on epoll.

The follow-up on the same host rotated Arena's GET, fixed-length POST and chunked POST equally.
gcannon 0.8.4 used four generator vCPUs, 1024 clients and pipeline depth one against two server
vCPUs. Each row shows the arm medians of four alternating 10-second pairs without instrumentation.
CPU is server cgroup time per response. Use these p99 values only within the same gcannon workload.

| Mixed workload | Replies/s, base → prototype | CPU µs/reply | p99 ms |
| --- | ---: | ---: | ---: |
| Keep-alive, paced at 75k/s | 75,156 → 75,116 | 26.34 → 26.00 | 62.5 → 51.3 |
| Keep-alive, full rate | 110,026 → 106,921 | 18.29 → 18.83 | 16.4 → 17.4 |
| One request per connection, full rate | 43,378 → 41,730 | 46.20 → 47.76 | 53.9 → 65.7 |

At 75k/s, CPU fell by 1.1–1.3% in all four pairs. p99 improved in two. Separate counter runs
measured 0.931 → 0.018 epoll add/remove pairs per reply. At full rate the baseline already
needed only 0.008 such pairs per keep-alive reply (prototype 0.004). With a fresh connection
each time, the counts were 0.043 → 0.037. gcannon reconnected after every response in this
workload and never reconnected in the keep-alive runs. All 18,100,348 measured responses were 2xx.
Rejected: retaining the read registration for an extra poll as a general loop change. With one
request per connection the prototype lost throughput and used more CPU in three of four pairs.

#### Retaining the read registration after the second HTTP request

On the same M1 Pro, a connection kept its read registration after receiving a second request.
Read readiness with no waiter disarmed the idle registration. Closing the socket released it.
The mixed gcannon workload and four-pair protocol were the same as above.

| Mixed workload | Replies/s, base → prototype | CPU µs/reply | p99 ms |
| --- | ---: | ---: | ---: |
| Keep-alive, paced at 75k/s | 75,095 → 75,129 | 26.46 → 25.92 | 36.3 → 45.8 |
| Keep-alive, full rate | 110,138 → 107,781 | 18.28 → 18.66 | 15.0 → 16.6 |
| One request per connection, full rate | 43,736 → 42,734 | 45.92 → 46.65 | 55.2 → 58.4 |

At 75k/s, epoll add/remove pairs per reply fell from 0.965 to 0.005 in a separate instrumented run.
CPU per reply fell in every timed pair (1.1–2.5%). Kernel CPU fell in all four, while user CPU
rose in all four. p99 improved in two pairs. At full rate the baseline already needed only 0.003
epoll add/remove pairs per keep-alive reply. All 18,168,535 timed responses were 2xx.
Rejected: enabling this prototype for HTTP. With one request per connection the retention path
never activated, yet throughput fell and p99 rose in every pair. The cause of that cost is unresolved.

#### CPU and ready-queue delay at 10,000 GET/s

On M1 Pro, the 16 KiB submission and Bootgly 1.4.4 used two Linux vCPUs each.
zrk 2.3.0 used four other vCPUs and 1024 persistent connections. Three uninstrumented
eight-second runs per rate gave the following medians. CPU includes accepting and closing
the connections. These runs use fewer workers and more requests per worker than the Arena.

| Offered GET/s | Thesis CPU µs/reply | Bootgly CPU µs/reply | Thesis scheduled p99 | Bootgly scheduled p99 |
| ---: | ---: | ---: | ---: | ---: |
| 10,000 | 59.6 | 69.0 | 3.29 ms | 3.64 ms |
| 40,000 | 26.9 | 31.4 | 5.33 ms | 7.77 ms |
| 80,000 | 22.0 | 19.4 | 11.18 ms | 9.35 ms |

In a separate sweep a loopback observer paired kernel timestamps of sampled GETs and
responses. A second probe sampled every 32nd read wake in Thesis and recorded the time
from seeing the ready watcher to resuming the reader. Each point ran for nine seconds.
The observer and the wake probe sample different requests. The wake probe reports 5 µs
buckets and flushes every 256 samples per worker, so adjacent rates share a partial batch.

| Offered GET/s | Thesis TCP p99 | Bootgly TCP p99 | Thesis read wake to resume, p99 |
| ---: | ---: | ---: | ---: |
| 10,000 | 0.87 ms | 0.67 ms | 0.30 ms |
| 20,000 | 1.21 ms | 0.79 ms | 0.66 ms |
| 40,000 | 1.70 ms | 0.85 ms | 0.65 ms |
| 60,000 | 4.70 ms | 1.23 ms | 2.40 ms |
| 80,000 | 9.51 ms | 2.02 ms | 5.92 ms |
| 100,000 | 10.54 ms | 3.10 ms | 7.06 ms |

At 10,000 GET/s, 4124 Excimer CPU samples from Thesis put 29.5% in
`Loop::pollEvents`, 16.3% in `Socket::send`, 9.1% in `Socket::readAvailable` and
7.2% in constructing or updating a `WatchedStream`. The sampler records the PHP frame
at the interrupt. A libc counter in a separate run recorded 2.01 empty reads, 2.01 empty
peeks and 1.01 epoll add/remove pairs per reply. Bootgly recorded fewer than 0.001 empty
reads and peeks per reply. On plain keep-alive sockets, a prototype waited for read
readiness before trying the next read. It reduced those counts to 0.01, 0.01 and 0.02.
Across the three uninstrumented runs per rate, its median CPU time was 52.6, 23.0 and
19.0 µs/reply. At 80,000 GET/s its median scheduled p99 rose to 25.67 ms.

Rejected: always waiting for readability before the next plain keep-alive read.
At full rate, three gcannon runs per arm rotated GET, fixed-length POST and chunked POST
over 256 connections. Median throughput fell from 120.2k to 109.2k replies/s on persistent
connections, from 95.0k to 86.4k with ten replies per connection, and from 47.3k to 42.4k
with a fresh connection per request. Median CPU per reply rose in all three workloads.

With the [full 16 KiB submission](https://github.com/http-arena/HttpArena/pull/1878#issuecomment-7539148739)
inserted into the published H1.1 Composite data on 2026-12-09, Thesis scored 2306.0 and
Bootgly scored 2245.5. With Flagship, Emerging and Experimental selected, their projected
ranks were 75 and 77 of 154 with Tuned shown, or 57 and 59 of 126 with Tuned hidden.
The PR bot reported 30 of 39 for its own comparison.

#### One read attempt after the keep-alive checkpoint

These measurements used `be29b65e` with the buffered chunked POST change above,
before the HTTP and epoll changes in `dee78d0c` and `72bc0e46`.
A contended idle read called `Socket::tryRead()` after the checkpoint.
If no bytes were ready, `Socket::read()` tried the socket again before waiting. Both attempts
called `fread()` and checked EOF. Keep the checkpoint and the same deadline, then call
`Socket::read()` directly. This still reads any bytes already available, including TLS plaintext.

Run `examples/http-arena.php` on Linux x86_64 in Docker with one PHP 8.6.0 ZTS worker,
CLI OPcache, tracing JIT (128 MiB), `zend.assertions=-1` and `XDEBUG_MODE=off`. Pin zrk 2.3.0
and PHP to separate vCPUs. Start a fresh worker per sample, warm it at 15,000 GET/s on 128
connections for two seconds, then run in ABBA ABBA order. Use the same URL for both phases.

```sh
ulimit -n 16384
zrk -t 1 -c 16 -R 15625 -d 20s --format json 'http://127.0.0.1:8080/baseline11?a=1&b=2'
```

The first row divides the Arena rate and connection count by 64 to model the average
load per worker. The other rows keep all 1024 connections on one worker. CPU is the change
in the worker's Linux `schedstat` runtime per completed reply. These are arm medians over
four pairs. zrk includes schedule lag in p99.

| Offered GET/s | Connections | Seconds | Replies/s before → after | CPU µs/reply | Scheduled p99 ms |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 15,625 | 16 | 20 | 15,624 → 15,623 | 37.27 → 37.75 | 15.83 → 11.19 |
| 15,625 | 1024 | 10 | 15,390 → 15,432 | 51.24 → 50.92 | 30.60 → 18.79 |
| 10,000 | 1024 | 10 | 9836 → 9853 | 57.29 → 56.55 | 29.04 → 39.44 |

At 15,625 GET/s, p99 fell in three pairs at each connection count. With 16 connections the
fourth pair went from 4.79 to 14.79 ms. Two earlier ten-second pairs on different vCPUs both
had higher p99 after the change, with one run reaching 186 ms. At 10,000 GET/s each version
won two pairs on p99. All 4,525,013 timed replies were 2xx. The tail varies too much to
predict the effect on the 64-worker Arena run.

Separate four-second runs at 15,625 GET/s with 1024 connections counted empty reads
excluding EOF in `Socket::readAvailable()` and waits for readability over the worker lifetime.
Empty reads fell from 119,134 for 60,049 replies to 62,256 for 61,542 replies (1.98 → 1.01
per reply). Readiness waits stayed close to one per reply (60,018 → 62,256).
With 16 connections over six seconds, empty reads per reply fell from 1.83 to 0.96.
The number of waits per reply rose from 0.92 to 0.96.

For saturation controls, repeat the simultaneous wrk setup from
[the chunked POST comparison](#collecting-a-buffered-chunked-post) on the same host.
Use three threads per client and swap the ports in ABBA order. The mix assigns one
thread each to GET, Content-Length POST and chunked POST. Run the mix for five seconds
after a two-second warm-up. With 126 connections per arm, the paired throughput change
was −1.47% over four pairs. On another pair of vCPUs with normal class loading, throughput
fell in six of eight pairs (paired median −0.86%). A ready read now also runs the socket's
pacer and exclusive read guard.

The first row below shows medians for the eight pairs. Each other row uses four pairs
of four-second runs. Close after one response with `Connection: close` on 63 connections.
For mixed depth, add six clients per arm sending `pipeline.raw` in batches of 16 to the
126 depth-one clients. That row reports combined throughput and CPU, with p99 for depth
one alone. All timed replies in the table passed the status, length and body checks.

| Workload | Replies/s before → after | CPU µs/reply | Depth-one p99 ms |
| --- | ---: | ---: | ---: |
| Persistent mix | 19,333 → 19,157 | 24.75 → 25.20 | 19.95 → 19.87 |
| Persistent GET | 19,308 → 18,390 | 25.96 → 26.83 | 50.20 → 83.66 |
| Mix, one reply per connection | 6345 → 6405 | 77.83 → 77.24 | 43.04 → 41.69 |
| Mix with pipelines | 17,249 → 16,841 | 29.41 → 29.93 | 23.89 → 25.36 |

With pipelines, depth-one throughput fell in all four pairs (16,444 → 15,947 replies/s).
At saturation most clients already have bytes ready after the checkpoint. Avoiding a
second empty read offers little there. The savings in empty reads at a fixed rate come
with a throughput cost at saturation.

#### How much does the keep-alive connection split matter?

With the same base and both optimizations above, start 64 copies of
`examples/http-arena.php` on one Linux port with
`SO_REUSEPORT`. Use the PHP and zrk versions above. Count the extra socket descriptors
in each worker's `/proc/<pid>/fd` one second into each run. The host had a four-CPU
quota, so use this test only to measure how Linux distributes the connections.

Run zrk 12 times with `-t 64 -c 1024 -R 64000 -d 3s` on the same GET. Two snapshots
accounted for only 99 and 1008 connections during startup. Across the ten complete
snapshots, the busiest worker held 25–31 connections and the least busy held 5–9.
Of 640 worker observations, 30 had at least 24 connections. They accounted for 770
of 10,240 connections (7.5%). Two held at least 28.

To isolate the split, give two workers separate ports and one vCPU each. Pin one
single-threaded zrk process per port to two other vCPUs. Keep 32 connections and
31,250 GET/s in total, the average share of two Arena workers. Divide the rate in
proportion to the connection count. Start fresh workers, warm both at 15,625 GET/s
for two seconds, then measure for 12 seconds. Alternate AB and BA and swap which
worker receives the larger share. Merge the two zrk histograms before taking p99.

| Connections | Pairs | Median replies/s | Median scheduled p99 | Pairs with higher p99 under uneven load |
| --- | ---: | ---: | ---: | ---: |
| 16/16 → 24/8 | 6 | 31,238 → 31,244 | 58.90 → 102.85 ms | 4 |
| 16/16 → 28/4 | 4 | 31,242 → 31,239 | 40.91 → 90.91 ms | 3 |

In the first series, the median worker used 74% of a vCPU with 16 connections.
With 24 and 8, the respective medians were 92% and 45%. The largest p99 of that
series (603 ms) occurred with 16 connections each. On one of those workers zrk
reported 619 ms of schedule lag. In the second series the worker with 28 connections
used a median 96% of a vCPU. In one run it reached 99.6% and served 23,478 of
27,344 offered GET/s. The combined rate fell to 27,384 replies/s with p99 of 1.73 s.
That run is included in the table as an overload case. All 7,444,513 replies were 2xx.

#### Worker placement in latency-1m

The [unpinned run in PR 1976](https://github.com/http-arena/HttpArena/pull/1976#issuecomment-7721222521)
used GC and delivered 994,086 replies/s with p99 of 1325.568 ms. In the
[previous run](https://github.com/http-arena/HttpArena/pull/1976#issuecomment-7720980989)
the same packages with GC off delivered 995,651 replies/s with p99 of 558.848 ms.
An [earlier run](https://github.com/http-arena/HttpArena/pull/1976#issuecomment-7669615983)
with other package revisions and GC on reached 49.968 ms. A single comparison cannot isolate GC.

[zrk 2.3.0](https://github.com/zoxy-io/zrk/blob/v2.3.0/src/connection.zig)
schedules one request every 1024 µs on each connection. Only one request can be in flight per connection.
Each late response leaves less time for the next request to meet its schedule.
The [unpinned result](https://github.com/vudaltsov/HttpArena/blob/86ff4c9001ebea7071c22045571ac2168dda4813/site/data/results/thesis-http-server.json#L189-L213)
has a mean of 29.513 ms. With 1024 connections, the mean time from actual send to reply is at most
1024 / 994,086 seconds, about 1.03 ms. At least 28.48 ms of the mean was spent behind schedule.
Even if all the in-flight time belonged to the slowest 1%, those requests could average only about
103 ms in flight. The published p99 includes a substantial backlog before the server receives the requests.

The [run with worker affinity](https://github.com/http-arena/HttpArena/pull/1976#issuecomment-7729306670)
at `32f2f9206` kept GC enabled. In `latency-1m` the rate fell to 988,318 replies/s and p99 rose
24.6% to 1652.224 ms. The [mean](https://github.com/vudaltsov/HttpArena/blob/7c07ed25a749fd681ecca0da71d034f9884f11ca/site/data/results/thesis-http-server.json#L189-L213)
rose to 79.154 ms. CPU per reply barely changed (61.81 to 61.77 µs) and p99.9 fell from
2991.104 to 2302.976 ms. In `connections-1m`, p99 fell from 632 to 302 µs and CPU per reply
from 127.92 to 109.61 µs at almost the same rate. This pair gives no evidence of a lower
`latency-1m` p99 on Arena. It has no measurements of worker placement, connection counts per
worker or GC pauses.

On the Linux benchmark host (Ryzen 7 3700X, SMT off), use the
[entry at 41e38a592](https://github.com/vudaltsov/HttpArena/tree/41e38a5921de8f54dc123cd0e08cb6040a9173a5/frameworks/thesis-http-server)
with its locked Composer dependencies, PHP 8.6.0 ZTS, pcntl, tracing JIT (128 MiB) and `zend.enable_gc=1`.
The PHP image was `php@sha256:9bc69093cdff73d2dcf12bc34f4c308b8496a27dc3e6a4d0c332877289c6bf13`.
Run two PHP processes on CPUs 6 and 7 with the original `start.sh`. For B, give each process one of
those CPUs with `taskset -c` before launching PHP. Keep `SO_REUSEPORT` and the handler unchanged.
Run zrk on CPUs 3 and 4 in the same isolated Docker network namespace.

```sh
taskset -c 3,4 zrk -t 2 -c 32 -R 31250 -d 20s --format json --plain \
  'http://127.0.0.1:8080/baseline11?a=1&b=2'
```

The [Arena server](https://github.com/http-arena/HttpArena/blob/e5ffc442920685d9087cb2b9f22efcfcd7c54629/site/content/docs/hardware/_index.md)
has 64 logical CPUs on 32 physical cores. The command matches the mean load per worker.
With `-c 64 -R 62500` it matches the mean load per physical core. Neither reproduces SMT.
Start fresh workers for each run and warm them for two seconds at the same rate.
Run ABBA twice at each load, then repeat in BAAB order. Keep all six pairs.
The host lock was present when the final BAAB series started and gone at cleanup.
Exclusive access through the end of that series is unconfirmed.
Measure worker runtime and time runnable but waiting for CPU from Linux `/proc/<pid>/schedstat`.
Read migrations from `/proc/<pid>/sched` and `gc_status()` at worker shutdown.

These are medians across runs, before and after pinning. Wait time sums both workers over 20 seconds.
All 22,497,175 measured requests returned 2xx. GC was enabled and ran zero times in every worker.

| GET/s offered | Connections | Replies/s | CPU µs/reply | Runnable wait (ms) | p99 (µs) | p99.9 (µs) |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 31,250 | 32 | 31,248 → 31,248 | 34.10 → 34.28 | 305 → 12 | 133.5 → 95 | 340.5 → 192 |
| 62,500 | 64 | 62,488 → 62,488 | 26.93 → 28.38 | 2553 → 5 | 1959.5 → 191.5 | 3530 → 4394 |

Taking the percentage change within each pair, median p99 fell by 28.2% and 90.0% respectively.
The reduction reached 30% in three of six pairs at the lower rate and five of six at the higher rate.
The first four pairs alone reached 30% in two and four pairs respectively.
At 62,500 GET/s the two workers migrated a median of 2042 times per run before pinning and never
afterwards. Even the pinned workers had one run with 113 ms of runnable wait and p99 of 3075 µs,
up from 2387 µs. At that rate pinning also raised median CPU per reply and p99.9.
Worker placement can reduce scheduling delay. It cannot guarantee a 30% gain or establish
which workers fell behind on Arena, where we have no per-worker measurements.

In the entry’s Bash launcher, read the allowed CPU IDs once with
[`pcntl_getcpuaffinity()`](https://www.php.net/pcntl_getcpuaffinity).
Arena uses a non-contiguous set (`0-31,64-95`). Use the original command if the number of workers
differs from the number of CPUs. Keep the original signal traps and PID tracking.

```bash
read -ra cpus <<< "$(php -r 'echo implode(" ", pcntl_getcpuaffinity());')"
for ((i=0; i<workers; ++i)); do
    pin=()
    if (( workers == ${#cpus[@]} )); then
        pin=(taskset -c "${cpus[i]}")
    fi
    "${pin[@]}" php -d zend.enable_gc=1 -d memory_limit=1G -d opcache.enable_cli=1 \
        -d opcache.jit=tracing -d opcache.jit_buffer_size=128M server.php &
    pids="$pids $!"
done
```

At the full target of 1,000,000 GET/s with 1024 connections and two generator threads, both
variants overloaded the two server cores. In one 20-second pair without warm-up they served
113,949 and 113,550 replies/s. Both recorded p99 of 17.49 seconds. Peak schedule lag was
17.70 and 17.84 seconds. Each worker ran GC once and spent 0.93–1.31 ms in the collector.
This pair shows the effect of backlog. It cannot tell us how much pinning will save on Arena.

Two shorter ABBA controls used the same two workers. With 64 clients posting `3` to the same URL
at 62,500 requests/s for eight seconds after two seconds of warm-up, median p99 fell from
327.5 to 218 µs and CPU per reply from 30.50 to 30.14 µs. With 128 clients in zrk's `--closed`
mode for six seconds after one second of warm-up, GET throughput fell from 129,558 to 128,666
replies/s and round-trip p99 rose from 1432 to 1512 µs. The workers barely waited for CPU in
either control. Check throughput and p99.9 before adopting affinity on a different host.

Rejected in preliminary tests at monorepo revision `5447b3f9`: changing the HTTP read path
to fix this tail. With one pinned worker, 16 clients and 15,625 GET/s, a prototype read first
and yielded only if the read had not suspended in the current tick. In an ABBA run with
one second of warm-up and five seconds of measurement, p99 was 63, 66, 70 and 75 µs.
Another prototype waited for plaintext read readiness in place of the keep-alive checkpoint.
It reduced p99 from 251 to 119 µs at 39,063 GET/s on 40 connections in one pair. At 54,688
GET/s on 56 connections it delivered 52,968 replies/s against 54,653 and p99 rose from
6.8 to 153 ms. Keep the optimistic read after the checkpoint.

### Cycle collection on idle HTTP connections

On Linux with PHP 8.6.0 ZTS at `a29cf8b0`, one worker held 15,625 loopback TCP connections
to a separate client process. This is one worker's share of a million connections split evenly
64 ways. Each row used a fresh process. With automatic cycle collection disabled, retain the
live objects and the loop in an array. Before each call to `gc_collect_cycles()`, copy the array
by assignment and unset the copy so the collector sees the array as a possible root.
Measure elapsed time with `hrtime()` and PHP heap use with `memory_get_usage()`.

| Live objects | Heap (MiB) | First collection (ms) | Median of next five (ms) |
| --- | ---: | ---: | ---: |
| TCP streams | 9.7 | 0.14 | 0.01 |
| Streams registered with edge-triggered `Io\Poll` | 19.2 | 18.46 | 0.39 |
| `StreamWatcher::onReadable()` with an empty callback | 42.6 | 28.44 | 16.80 |
| Poll registrations and a suspended Fiber per stream | 281.3 | 25.24 | 13.43 |
| Poll registrations and a task awaiting its own Deferred per stream | 297.2 | 87.51 | 85.08 |
| Tasks waiting for read readiness with `StreamWatcher` | 314.7 | 112.61 | 131.99 |
| Tasks waiting in `Socket::read(1)` | 323.2 | 176.06 | 158.38 |
| HTTP keep-alive after one GET per connection | 376.5 | 548.32 | 337.89 |

These are alternative ways to wait. Subtracting adjacent rows cannot isolate the cost of a
class. Every collection returned zero. Suspended Fibers account for much of the heap, while
the collector spent more time traversing tasks and their waiting state. The forced passes
measure traversal cost. They do not predict how often automatic collection runs.

#### Releasing the task between requests

A prototype ended the task after a response when the input buffer was empty. A one-shot
readable callback started another task on the same connection. In a separate comparison
each client received two consecutive HTTP 200 responses before measurement.

| Idle state | Heap (MiB) | First collection (ms) | Median of next five (ms) |
| --- | ---: | ---: | ---: |
| Connection task waiting for input | 377.2 | 268.49 | 505.97 |
| Readable callback | 85.4 | 254.40 | 98.29 |

With automatic GC and tracing JIT, schedule one GET per connection every four seconds.
After five seconds measure ten seconds from scheduled send to reply. In the first pair,
scheduled p99 was 623 ms with callbacks and 708 ms with connection tasks. The next task
run measured 847 ms. The callback run and both runs of a further pair overran the client
schedule. Only three of six runs completed, so the latency comparison is inconclusive.

The prototype handled sequential plaintext GETs with immediate responses. It skipped the
idle deadline and repeated connection setup on wake. Before considering a change, preserve
connection events, timeouts, cancellation, shutdown and disconnect monitoring. Check buffered
TLS and pipelined input, then measure task creation cost on busy connections as well as idle heap.

### TLS echo on the Arena 8gbit profile

The Arena fixture sends 10,240 bytes to `POST /echo` and reads them back. On M1 Pro,
two server vCPUs and four separate zrk vCPUs ran at 4,000 requests/s over 16 TLS
connections. Three alternating 10-second runs gave the following median cgroup CPU
time per reply. Separate six-second runs counted successful OpenSSL calls in the workers.

| Entry | CPU µs/reply | SSL_read/reply | SSL_write/reply |
| --- | ---: | ---: | ---: |
| Bootgly 1.4.4 | 61.2 | 1 | 1 |
| Thesis at Arena submission ce160e06 | 88.1 | 2 | 3 |
| Thesis with a buffered echo handler | 81.5 | 2 | 2 |

At the defaults, the keep-alive head read takes up to 8 KiB and the response writer
sends the head separately for a known body longer than 8 KiB. In a separate series
the same streaming handler ran with a 16 KiB head-read ceiling and a 16 KiB ceiling
for joining an already available fixed-length body to its head. This took about one
successful SSL_read and one SSL_write per reply. Median CPU fell from 87.5 to 78.0
µs/reply across three eight-second pairs. The candidate used less CPU in each pair.
These counts measure library calls, not TCP packets. The changes were tested together.

One timed baseline run in each series recorded one client timeout. The measurements
establish a CPU difference on this fixture. They do not establish a p99 improvement
or cover fragmented uploads, slow peers, other body sizes or many idle sockets.

#### Adaptive keep-alive reads on mixed request sizes

On the same M1 Pro, compare a fixed 16 KiB first keep-alive read with an 8 KiB
start, doubling after a full read to a 64 KiB ceiling. After two consecutive reads
below half the requested size, halve it, down to 8 KiB. Both variants use the same
16 KiB fixed-length response coalescing threshold. Each of 32 persistent connections
cycles through a short GET and four echo POSTs of 1, 10, 24 and 56 KiB. A Go client
on four vCPUs paces 4,000 requests/s against two PHP workers on two other vCPUs.
It checks the status and every response byte. Each protocol has four alternating
eight-second pairs. These are medians across runs, with latency measured from the
client write to receipt and verification of the response.

| Protocol | CPU µs/reply, fixed → adaptive | p99 ms, fixed → adaptive |
| --- | ---: | ---: |
| HTTP | 107.10 → 105.79 | 3.28 → 3.95 |
| HTTPS | 119.62 → 121.17 | 3.79 → 4.62 |

All 512,000 timed replies passed. Adaptive HTTP used less CPU in three pairs,
HTTPS in two. A separate counter run saw 64 KiB requested on 39.8% of HTTP
keep-alive reads. On TLS 59.8% requested 32 KiB, none filled that read, and
none reached 64 KiB. Keep the adaptive ladder experimental: this mix showed
little CPU difference and no repeatable latency gain over fixed 16 KiB.

The submitted server now reads up to 16 KiB on each keep-alive head wait and can write
a ready fixed-length body of up to 16 KiB with its response head. On the official
[8gbit rerun](https://github.com/http-arena/HttpArena/pull/1878#issuecomment-7538471529),
CPU per reply fell from 159.33 to 122.08 µs and p99 from 337 to 269 µs against the
[previous run](https://github.com/http-arena/HttpArena/pull/1878#issuecomment-7537923942).
Rate was 49,302 and 49,267 replies/s respectively. Only 8gbit was remeasured.

### Worker count at a fixed request rate

On Linux x86_64 at `76461b5`, an open-loop client scheduled 10,000 routed GETs/s
across 1024 keep-alive sockets. Each PHP 8.6 tracing-JIT worker had its own vCPU
and shared the listening port. The client had a separate vCPU. Runs used three
seconds of warm-up and eight seconds of measurement, first with one, two and
four workers, then in reverse order. All 480,000 scheduled requests returned the
expected status and body, with zero skipped sends.

| Workers | Scheduled-send p99 (ms) | Actual-send p99 (ms) | Server CPU (µs/reply) | Summed RSS (MiB) | Summed PSS (MiB) |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 0.653 | 0.414 | 62.55 | 71.34 | 59.50 |
| 2 | 0.410 | 0.247 | 68.52 | 123.25 | 90.68 |
| 4 | 0.566 | 0.301 | 72.76 | 220.71 | 141.78 |

Values are medians of two runs. CPU comes from the workers' Linux scheduler
counters. RSS and PSS were sampled with the clients still connected. Two workers
lowered p99 against one in both orders. Four-worker scheduled-send p99 ranged
from 0.302 to 0.830 ms. One worker sustained the offered rate at the lowest CPU
and memory cost. These runs measure latency and resource use at fixed load.

At `a9bc752` on Docker arm64, each PHP worker had a dedicated vCPU. The generator used two other
vCPUs. Two passes in opposite orders targeted 10,000 GET/s with 1024 keep-alive connections, then
drove the three baseline templates at saturation with 4096 connections. All 5,094,492 replies were
2xx. The figures below are medians. The container column is the peak sampled by Docker stats.
RSS counts resident pages in each process. PSS divides the cost of shared pages among the processes.

| Workers | Fixed-rate replies/s | Container peak | Summed worker RSS | Summed worker PSS | Saturated mix replies/s |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 9971 | 63.5 MiB | 72.5 MiB | 59.4 MiB | 51,396 |
| 2 | 9972 | 82 MiB | 111.0 MiB | 80.9 MiB | 108,680 |
| 4 | 9971 | 120 MiB | 190.1 MiB | 121.7 MiB | 229,339 |

Under light traffic one worker could serve the target rate. At saturation the additional workers
used the extra CPU cores. These runs used local ZTS PHP and a different worker count from the
official HttpArena host.

## Gzip responses

- A short read from an InMemory body consumes its remaining bytes. Finish gzip on that read to send the
  footer with the payload. Other bodies can produce more data after a short read. Across the seven
  Arena JSON templates from `621e6cd`, mean HTTP/1 wire size fell from 988.7 to 977.0 bytes.
  Six pinned in-memory comparisons with tracing JIT reduced process CPU per request by 4.64% at
  the paired median. Five pairs improved. Reads of exactly 8192 bytes still check for EOF.
  On Docker loopback, four alternating pairs at `b74fc16`/`d828ae5` used one pinned server vCPU,
  1024 connections, three seconds of settling and eight seconds of measurement per arm. Throughput
  rose in three pairs, from 11,665 to 12,576 replies/s at the medians (+10.1% paired). Median p99
  fell from 126.6 to 121.7 ms. All 772,015 timed replies were 2xx with zero reconnects.
- For a buffered chunked body, combine the final response head with the first data chunk when the
  head and first payload each fit in 8 KiB. Send the head before reading a source that can wait.
  Re-encoding a response to close the connection can call application code, so discard the earlier
  buffering decision for chunked bodies in that case. A failed first read still sends the final head.
  Against `4c84c8a`, four pairs used four PHP workers, 4096 clients, the three official compressed
  JSON templates (25, 40 and 50 items), and a new TCP connection every 25 requests. All four pairs
  improved throughput (+65.6%, +4.1%, +17.9%, +9.8%). The paired median was +13.85%.
  Median p99 was 3.26 vs 2.68 s and rose in one pair. Docker memory peaks were 177.4 vs 180.2 MiB.
  All 2,584,933 timed replies were 2xx with no connection, read or timeout errors.
- Allocate the compressor after the first source read returns. With 150 response bodies waiting on
  that read, live PHP heap per suspended reader fell from 281.90 to 17.71 KiB. Once the first bytes
  have been compressed, both versions use about 282 KiB while waiting for more. Closing a body
  before reading it took 0.20 µs against 1.18 µs to create and close an eager compressor.
  On the seven-template in-memory JSON mix, six pairs cost 1.58% more CPU at the paired median.
- Rejected: setting a smaller deflate window for strings of at most 8192 bytes. A 16 KiB window
  saved 64 KiB per allocated context, with the same output across 27 payloads. Six JSON pairs showed
  no consistent CPU gain. With lazy allocation, a short string normally allocates and releases its
  compressor during the same read.
- Rejected: grouping gzip header edits, caching the derived fields by input header identity, and
  caching the last Accept-Encoding decision. In six balanced comparisons, grouped edits cost 9.8%
  more CPU on the JSON mix and the header cache cost 21.4% more. The cached negotiation won three
  of six pairs. A shortcut for exactly `gzip` also misses Arena's `gzip, br`.
- Rejected for the Arena workload: returning the original Headers when without() finds nothing to
  remove. For a middleware dropping an absent digest on GET it saved 5.03% CPU, and eight header
  lines took 94 vs 253 ns per no-op. The full JSON mix cost 4.53% more CPU in the first series
  and 2.45% more in an independent eight-pair series (five slower). Successful removals were flat.
- Rejected: caching the last encoded chunked head per connection. It added 6.50 MiB across 4096
  writers and raised JSON CPU by 2.73%. A single worker entry saved 1.83% at the paired median
  but retained the previous application's header fields across connections.
- Rejected: lowering zlib's memory level from 8 to 6 or 5. With 180 live compressors the PHP heap
  per context fell from 264 to 168 or 152 KiB. Compressing 256 KiB of high-entropy data in 8 KiB
  blocks cost 5.51, 9.54 and 11.93 ms of CPU respectively at the medians of three pinned runs.
  The lower levels also produced slightly larger output.

## HTTP/1 codec performance

Unless a different base is given, these decisions come from PHP 8.6 TCP and in-memory comparisons against `016ed2c`.
Revisit them if a profile shows a different workload or a PHP upgrade changes the cost.

- Rejected: scanning a path for escapable bytes before calling `strtr()`. Plain short paths saved
  0.07 µs per head, paths with brackets got slower, and TCP throughput changed by only 0.5%.
- Read Unix seconds directly for the built-in final WallClock. A custom PSR clock supplies its
  own timestamp on every response, including errors. Six tracing-JIT pairs drove 256 TCP clients
  with the server near 97% of one vCPU. Median GET throughput rose from 63.8k to 70.0k replies/s
  and the GET/POST mix from 58.8k to 63.0k. Paired server CPU per request fell by 7.69% and 7.89%.
  GET p99 at saturation rose from 8.02 to 10.39 ms. Mixed p99 fell from 10.57 to 9.44 ms.
  At a fixed 40k GET/s the CPU reduction was 5.72%. Measured from actual send, p99 was 11.18 vs
  10.90 ms. Measuring from scheduled send included variable client delay and gave 24.99 vs 30.93 ms.
- Keep the last GMT Date string and its Unix second in the worker. At `b2595f9`, six alternating
  pairs on PHP 8.6 with tracing JIT served 512 GETs per in-memory connection. Alternating one- and
  two-byte bodies missed the connection's response head cache. Reusing the date cut median exchange
  time from 5.55 to 5.15 µs (7.16% at the paired median). With identical bodies the paired change
  was +0.31%. When the clock changed on every encode, the isolated encoder cost 4.39% more.
- Rejected: caching the status line by HTTP version and status code. Creating and encoding a fresh
  response took 2.117 µs before and 2.110 µs after. The cache gave no TCP gain.
- Rejected: storing encoded field lines on each `Headers`. Reusing the same headers cut response
  encoding from 1.40 to 1.26 µs, but fresh headers went from 2.12 to 2.20 µs. Even with shared
  headers the TCP run stayed around 60k responses/s. Include fresh, shared and cloned headers in a retry.
- Rejected: special-casing GET and POST before the method token check. Tally counted 2.15% fewer
  parser instructions on a short GET. TCP throughput changed by 0.5% and batch p99 did not improve.
- Rejected: PCRE in place of `strcspn()` for forbidden bytes in a field value. With a 3 KB Cookie,
  the parser used 28% more instructions and TCP throughput fell from 49.4k to 43.5k requests/s.
- Rejected: trying `Buffer::readUntil()` before the bounded fill when the unread buffer fits within the chunk-size
  or trailer line limit. Against `0a5888f`, a buffered two-byte chunk took 5.7% less time to decode in memory.
  Splitting the CRLF of the size line across reads cost 5.7% more. Both effects held in all eight rounds.
  Across three one-worker Arena pairs on M1 Pro, median throughput was 53.2k/53.1k replies/s (base/candidate)
  on chunked POST and 57.1k/57.2k on the mix. The ranges overlapped on both workloads.
- Rejected: reading a whole first chunk with a plain size line directly from the buffer on the first body read.
  Against `7eaf938`, three HTTP Arena H1 mix pairs changed throughput by −1.6%, +33.2% and −44.3%.
  The two arms had 30–33% relative standard deviation. Neither the mix nor chunked POST showed a repeatable gain.

## Streamed request bodies on async

A local TCP client uploaded 24 sequential 8 MiB bodies in 64 KiB writes. The handler consumed
4 KiB per read. Another client sent short GETs continuously, one at a time. Both clients and the
server shared the PHP 8.6 event loop in Docker. Each response reported the body length for verification.
The table gives the medians of three runs for each version, alternating the order between pairs.

| Workload | Timed read on every transport read | Up to two immediate socket probes per tick |
| --- | ---: | ---: |
| 24 uploads of 8 MiB | 2576 ms | 992 ms |
| Concurrent GET p95 | 0.184 ms | 0.242 ms |
| 5 uploads of 24 KiB, 1 KiB every millisecond | 132.3 ms | 133.3 ms |

In a separate run with 16 probes per tick, uploads finished in 289 ms and GET p95 reached
0.433 ms. The two-probe budget limits the latency cost for concurrent requests. These are
closed-loop measurements, so the GET client completes fewer requests when uploads finish sooner.
