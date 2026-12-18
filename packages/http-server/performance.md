# HTTP/1 performance

Use [the server rules](AGENTS.md) for correctness and the [performance index](AGENTS.md#performance)
to select measurements for the task. For the original protocols, tables and older
comparisons, run `git show 55febc3e:packages/http-server/performance.md` from the monorepo root.

## What to measure next

1. **Full request parsing.** [ServerConnectionBench](benchmarks/ServerConnectionBench.php) reuses the
   parsed head after the first request. Add [changing requests](#building-headers-when-requests-vary)
   alongside it. Include repeated fields, a large Cookie and both POST formats.
2. **Delays during warm-up.** With [1024 active sockets](#socket-reads-and-writes), vary the number
   of requests per socket before timing. Correlate slow replies with poll batch size, queue length and
   time to resume on the same request. Check [client schedule lag](#worker-placement-in-latency-1m) too.
3. **Memory under load.** Measure [automatic GC](#cycle-collection-on-idle-http-connections) with
   many idle sockets and real handler allocations. For [slow downloads](#slow-readers-and-tcp-send-queues),
   compare total container memory, completed transfers and throughput with realistic round-trip times.

## How to compare runs

- Prioritize concurrent HTTP/1.1 keep-alive clients with one outstanding request per connection (depth one).
  Measure GET and POST over TCP. Compare CPU per response, throughput and p99. Use deep pipelines as a stress test.
- Use `make bench P=http-server` for Tally instruction counts. In-memory exchanges omit the listener,
  socket waits and disconnect watcher. A change to the non-socket writer can dominate that benchmark.
- For TCP, alternate base and candidate in both orders on the same host. Warm all workers and sockets,
  swap ports and keep the client on separate CPUs. Record the revision, PHP build, JIT status, GC, CPU limits,
  handler, framing, `TCP_NODELAY` and logging. A split write without `TCP_NODELAY` once added 40 ms.
- Check status, length and payload. Report errors, reconnects, offered and completed rates, CPU per
  checked reply and p99. Compare changes within pairs. A median of ratios can differ from the ratio
  of medians. Treat a gain as inconclusive if it disappears on reversing order or also shows up
  in a control that never runs the changed code.
- Run both a fixed rate and saturation. Include short-lived connections. When scheduling changes,
  mix depths one and 16 and report depth-one throughput and p99 separately. Total throughput can rise
  while depth-one clients wait longer. Batch p99 ends at the last reply. Record actual and scheduled
  send times for paced traffic.

## HTTP Arena H1 Baseline

Use the [routed example](examples/http-arena.php) with Arena's `get.raw`, `post_cl.raw` and
`post_chunked.raw` at depth one. Use the same templates, handler and PHP flags on both sides.
Check the file limit, established sockets, worker accepts and empty listen queues before timing.
gcannon 0.10.0 reported 4096 clients with only about 1020 open under a 1024 descriptor limit.
A backlog of 511 overflowed during startup. Even with 4096 established connections, 1631 were
still waiting for accept after five seconds on one Xeon core. Allow time for the queue to drain.

- At `b2e389c`, passing raw strings to the writer gained 7.36% and 5.70% throughput on one and
  two Xeon cores after 30 s of warm-up. Rejected because it split framing, writing and cleanup into
  string and reader paths. Moving shared headers into the handler added only 1–2% on two cores.
- The [bundled entry](https://github.com/http-arena/HttpArena/pull/1878) and the
  [Composer entry](https://github.com/http-arena/HttpArena/pull/1976) used different handlers
  and packages. With the exchange fixes in `dee78d0c`, repeated GETs took 136k instructions per
  response in both. Rotating templates took 188k for Composer vs 180k bundled. TCP results
  reversed when ports changed. In six same-port trials the fixed entry trailed by 1.1% at the
  paired median and won three. Use the same application code to attribute CPU differences.
- On the Xeon, function JIT lost 19–22% against tracing JIT. Disabling GC, removing an inactive
  Xdebug, changing the native fiber stack by one page and switching ZTS/NTS builds gave no reliable
  gain. Keep GC on. Record the build and verify JIT in every worker.

## Request parsing and dispatch

### Building headers when requests vary

At `98c9a537`, `Headers` started appending each validated and trimmed value directly. Removing
the temporary list and second loop saved 17% CPU for six fields. In 12 pairs `RequestHead::parse()`
saved 5.8% for a proxied GET and 4.5% for a JSON POST. A 3 KiB Cookie cut the GET gain to 1.5%
(7/12 wins). Host alone leaves no fields to construct.

On Linux x86_64 we compared `faed180d` against `8f6b4fa5`. Only `Headers` changed in the code under test.
The table shows median paired changes in server CPU per checked reply and how often CPU fell.
One PHP 8.6 ZTS worker with tracing JIT and the loopback client ran on separate CPUs.
Each sample used a fresh worker, 550 ms of warm-up and 1.2–1.54 s of measurement.
Both mixes varied path, query, request ID, forwarded IP and JSON size, with a 3 KiB Cookie every
eighth request. The second also used single-chunk POSTs and two `X-Tag` fields per request.

| Routed mix | 64 sockets at saturation | 16 sockets at 10k/s |
| --- | ---: | ---: |
| GET and fixed-length POST | −2.84% (8/8) | −1.56% (7/8) |
| GET and both POST formats, repeated fields | −0.72% (8/8) | −0.10% (5/8) |

With 1024 sockets the second mix showed no consistent saving (+0.24% at saturation, +1.10% at 10k/s).
After 2 s of warm-up the same mix saved 0.68% at saturation with 64 sockets (7/8) and under 0.02%
at 10k/s with 1024 (4/8). Earlier short arm64 runs of the first mix saved 3.7% and 3.4%.

In a control without Cookies we varied only one ignored `X-Tag` between two equal-length values
on each socket. At saturation with 64 sockets, full parses rose from zero to 99.9% after warm-up.
CPU rose in all six pairs at each load, from 22.66 to 35.81 µs/reply at saturation and from 45.20
to 60.61 µs at 10k/s with 16 sockets. The [prototype](#changing-the-request-line-on-a-keep-alive-connection)
that reused fields across paths would also miss on a changed field.

### Changing the request line on a keep-alive connection

Keep the last parsed head per connection up to 1 KiB excluding the final delimiter. Require an
exact match including the request line. Preserve trailing bytes and create a fresh request and
body reader. From `27496ba` to `b308384f`, 64 clients repeating GET went from 49.8k to 57.1k replies/s.
Alternating paths missed every time. Arena missed only once per connection in 700k requests, so four slots
gave no extra hits. Sharing heads through weak references saved 3.4 MiB for 4096 identical GETs,
gave no throughput gain and made unique heads 7.8% slower.

Rejected partial reuse after a request-line change at `a4d23f6b`. The prototype needed matching
versions, validated Host and effective scheme even after an absolute target. It held
64 extra bytes per cached head in the shared-Host probe. Stable fields saved 35% server CPU with
six extra headers. A changing incoming request ID erased the reliable TCP gain. An ID generated
by the application has no effect on matching.

Only adjacent, eligible requests on one server connection count. Over 24 pairs of buffered GET
runs, reuse broke even when all fields matched on 5–10% of path changes. With no matches the prototype
cost 0.25 µs direct and 0.13 µs behind a trusted proxy. At 20% it saved 0.28 and 0.58 µs.
Revisit only with measured field repetition and a substantial share of CPU in parsing.

### HTTP/1 codec performance

Keep the wire checks and the ordinary `Headers` validation. Use plain `trim()` after validating the
whole value. Against `ce117341` on Linux x86_64, ten pairs saved 9.4% CPU in `Fields::lines()` and
9.9% in `Headers` construction. Full parsing saved 5.3–5.4% for proxied GET, JSON POST and GET
with a 3 KiB Cookie.

After 2 s of warm-up on the [changing mix](#building-headers-when-requests-vary), CPU per reply at
saturation fell 1.58% and 1.81% across two series with 64 sockets (14/14 pairs) and 2.07% with
1024 (7/8). At 10k/s with 1024 sockets the change reversed (+1.01%, −1.02%). No clear p99 gain there.

| Rejected change | Evidence |
| --- | --- |
| Scan the name with `strspn()` to find the colon | Added 0.58% CPU to plain `trim()` at saturation with 64 sockets. |
| Handle string inputs separately in `Headers` | Saved 11.8% on strings alone. Parsed fields are already lists. |
| PCRE for tokens | Added 2.3% CPU on varying requests compared with the simpler `Headers` alone. |
| PCRE for field lines or forbidden value bytes | Both slowed large Cookies. |
| Special cases for GET and POST | TCP throughput changed by 0.5%. |
| Scan before path escaping | Slower on paths with brackets, only 0.5% change on TCP. |
| Return the delimiter offset from a fill | Helped 24 KB heads. Fragmented TCP fell from 904 to 836 requests/s. |
| Skip empty suffix writes on exact or prefix hits | No reliable gain after JIT and class-loading controls. |
| Reset to the suffix or store an offset | Saved 25 or 60 ns. The offset retained 4 MiB more on 4096 idle sockets. |
| Read size or trailers before bounded fill | Split CRLF cost 5.7% more in memory. No repeatable TCP gain. |
| Skip size-line substrings for plain chunks | p99 rose in both pairs. |

### Routing and events

- For a fixed GET at `76461b5`, bypassing the router saved 4.63% CPU. Bypassing routing and
  computation saved 13.63%. Replaying the encoded reply after reading the head saved 25.16%.
  These probes overlap. A real route still needs method handling, context and events.
- Rejected replacing exact lookups with `?? null`. Saving 17 ns in isolation and 6–8% throughput
  gains on one worker did not repeat on four workers. Skipping decoder setup for empty bodies
  raised GET CPU by 4% and mixed p99 by 19%.
- `Request::$query` uses `parse_str()` on first access since `25142d50`. The old `Query` probes
  tested a different parser. A percent scan and packed pairs hurt some short queries. Sharing
  objects extended lifetimes, a URI WeakMap held another 14.84 MiB on 256 connections, and caching
  parsed pairs raised TCP CPU for repeated (+2.23%) and unique (+6.18%) queries.
- Resolve request subscriptions when the listener starts. Check `listens()` before creating `RouteMatched`.
  Against `f055ebf`, 512 in-memory GETs with no subscribers cost 2.1% more instructions with
  preselection, 3.7% more with per-request checks and 20.2% more with unconditional dispatch.
  Unconditional route events added 3.42% without subscribers. Passing completion flags by
  reference also cost more than callbacks.

## Scheduling and socket I/O

### Socket reads and writes

At `faed180d` on Linux x86_64, `Socket::send()` appeared in 39% of CPU samples for a repeated GET
with 256 busy sockets. For the [changing mix](#building-headers-when-requests-vary) with 64 busy
sockets, 25% of samples included `RequestHead::parse()`, 20% `Socket::send()` and 5% `Socket::readAvailable()`.
Each profile had 2048 samples including kernel work. An earlier `stream_socket_sendto()` trial
helped GET but raised mixed CPU by 3.25% and p99 in both pairs.

At 10k/s the changing mix averaged one empty read and one poll add/remove pair per reply with
both 16 and 1024 sockets. At saturation with 64 sockets it averaged 0.002 of each.
The same sequence of requests at 10k/s gave these medians over three runs after 1.536 s of
warm-up on all sockets. Each run lasted 4.608 s. The client sent every 100 µs or added a
random offset of 0–90 µs to each scheduled time. Latency starts at actual send.

| Open / active sockets | CPU per reply, regular / random | p99, regular / random |
| --- | ---: | ---: |
| 16 / 16 | 66.4 / 64.9 µs | 61 / 89 µs |
| 1024 / 16 | 71.3 / 67.5 µs | 63 / 96 µs |
| 1024 / 1024 | 70.2 / 68.9 µs | 67 / 107 µs |

Check successive windows before changing scheduling. With only 550 ms of warm-up and all 1024
sockets active, median p99 over three runs fell from 1512 to 75, 72 and 67 µs across four
1.536 s windows on the same connections. No GC ran. A separate probe saw long waits from
readiness to task resumption in the first window. It did not establish the cause.

- `72bc0e46` switched unbuffered epoll waits to edge notifications. At 15,625 GET/s on one
  x86_64 worker CPU fell from 53.65 to 35.79 µs/reply with 1024 connections and from 28.46
  to 28.05 µs with 16. A level-triggered read can enable PHP buffer scans across all watchers.
  Read the [stream polling rules](../async/agents/streams.md) before changing registrations.
- Keep one checkpoint before reading each head. On an empty keep-alive socket with shared
  deadlines, `SocketDeadlines::read()` yields. Other paths yield in `HeadReader`. Removing the
  duplicate yield saved 5.59% mixed CPU with 256 clients against `e55bdf7`. One GET client cost
  2.43% more. At 4096 clients only 109 of 4000 probes found bytes before yielding. All did after.
- Call `Socket::read()` once after yielding. It tries available bytes before waiting. The probe
  behind `2936616a` cut empty reads from 1.98 to 1.01 per reply at 15,625 GET/s and 1024 sockets.
  The experiment used the old epoll implementation. At saturation the mix lost 0.86% over eight pairs,
  and depth-one throughput fell in all four pairs with pipelines. Recheck both costs together.

### Scheduling changes rejected so far

| Change | Reason |
| --- | --- |
| Probe before yielding or yield only after an immediate read | Extra empty reads or inconsistent results. |
| Drop the yield before the socket read | Lost throughput in all four mixed Arena pairs at `77310666`. |
| Always wait for plaintext readiness | Saved CPU at fixed rates but raised p99 at 80k/s and lost saturated rate. |
| Retain a read registration for another poll or after request two | Fewer epoll calls but higher CPU at saturation. |
| Batch two buffered requests | Total rate rose 10% but depth-one rate fell 26%. |
| Batch four or eight | Depth-one p99 rose from 1.78 to 3.17 or 5.22 ms. |
| Limit skipped yields with a listener pacer | Both budgets lost throughput at depth one and on pipelines alone. |
| Drop the checkpoint cancellation wake | Higher p99 in all four Arena GET/POST pairs. |
| Skip the disconnect probe with pipelined bytes | Lost 2% and 21% mixed throughput. |
| Move connections across workers | Lost scoped values or cancellation callbacks. |
| Batch continuations or nest a handler fiber | GET p99 rose from 94.5 to 159.3 ms or idle RSS more than doubled. |

Replacing just the buffered checkpoint with a cancellation check raised pipeline-only throughput
32–51%. With 32 clients of each depth, depth-one throughput fell 80% and p99 rose from 4.08 to
9.01 ms. Always finish the first response before the next handler runs. It may wait for the
client to receive that response, and a failed write must stop dispatch.

Both registration prototypes also lost throughput on fresh connections. The second never retained
a registration there. Resolve that unexplained control regression before attributing the cost to epoll.

### Async queue, cancellation and timer checks

- A packed checkpoint queue saved only 0.07 µs at 4096 fibers and regressed in two of six pairs.
  Looking up the task first and testing `Suspension` before `Task` saved 3.5% per checkpoint
  with 128 tasks. Added to the simpler `Headers` constructor, CPU rose 0.2% at saturation (15/32 wins).
- At `758275ef`, queuing `PendingCallback` directly and checking cancellation before the shield
  changed server CPU by less than 0.6% on both paced GET and saturated mixed traffic. Skipping
  timer compaction when nothing was due saved 3.56% on the mix but cost 4.93% on paced GET.
- Share one timer across socket operations with equal positive timeouts. Sharing the idle timer
  raised Arena throughput 26.5%. Separate timestamp and socket arrays saved 750 kB at 4096 entries
  but lost throughput in all three pairs. Replacing two `Instant` reads saved just 154 ns in isolation.
- Start timing before the first write. Waiting for the write watcher misses mutex and pacer delays.
  Removing deadlines from the in-memory writer saved 19.1% of instructions but removed the entire
  scope and timer. A heap change alone saved about 1%. Measure that scope only for non-socket writers.

### Peer disconnect cancellation

Keep a queued first check and a socket callback. On Linux plaintext epoll, watch for read hangup.
Let the decoder finish before probing and keep a pipelined byte. Against `d89b464`, callbacks added
about 2 MiB RSS for 1000 waiting handlers. Five connect/close cycles returned to the same PHP heap.
The pipeline throughput difference reversed on longer samples.

Rejected a group and daemon per exchange (77.1k → 40.4k GET/s), a companion fiber per connection
(about 26 MiB extra RSS per 1000 handlers) and periodic scans. At 100 ms, scans consumed 2.27%
of a core while idle and lost 13.6% of GET throughput. A one-second interval delayed detection.

## Bodies and response writes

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

### Collecting a buffered chunked POST

- For `readBytes()`, collect a single plain chunk already in the buffer only after the body is
  claimed and the size, limits and exact terminator with no trailers have been checked. Leave
  partial input, extensions, failures, pending Continue and completion callbacks to the reader.
  At `82295724`, 512 in-memory requests went from 73.13M to 67.73M instructions. In eight
  simultaneous loopback pairs on x86_64 sharing a server vCPU, the two-byte Arena chunk gained
  6.15% throughput with normal class loading. Fixed POST changed by −0.46%.
- Rejected a general first-read shortcut. It had no repeatable TCP benefit. Combining the decoded
  budget and failure tracking with the decoder lost all three warmed two-core trials. Calling
  its protected payload method directly cost 1.6% on the mix. Keep the reader boundary.
- Reuse `BodyInput` only with the minimum rate disabled. Every configured rate needs fresh credit.
  Delaying construction saved 112 bytes after GET and nothing after POST. Reusing an entire
  `Exchange` saved 0.36% in a prototype with the raw writer. Keep a fresh exchange per request.
- Returning `null` at EOF avoided the old exception cost. A shared exception exposed its original
  allocation and identity. Keep body ownership and collection limits in comparisons. At `08254a2`
  chunked POST used 10% more CPU than at `19bdc1d` even without sockets. The readers and buffered
  path have since changed. Separate fixed, buffered chunked and fragmented uploads in a retest.

### Streamed request bodies on async

With no minimum rate and a positive idle timeout, check cancellation and allow two immediate
socket probes per connection per tick. Unlimited probes consumed 16 KiB before yielding,
delayed cancellation and bypassed a zero timeout. With 24 uploads of 8 MiB and concurrent GETs
on one PHP loop, two probes cut upload time from 2576 to 992 ms and raised GET p95 from 0.184 to
0.242 ms. Sixteen probes took 289 ms but raised p95 to 0.433 ms. Slow uploads barely changed.
Use an independent client at fixed rate to check fairness.

### Response framing and TLS

- Send the head before a read that may block. A partial echo client can wait for that head before
  sending the rest. Join an available fixed-length body up to 16 KiB. Use 64 KiB blocks for larger
  buffered output, 16 KiB for files and 8 KiB for other streams.
- For a 10 KiB TLS echo on M1 Pro, raising the first keep-alive read and the join limit together
  from 8 to 16 KiB reduced successful SSL calls from two reads and three writes to about one each.
  At 4000/s CPU fell from 87.5 to 78.0 µs/reply. The
  [Arena rerun](https://github.com/http-arena/HttpArena/pull/1878#issuecomment-7538471529)
  measured 122.08 µs against [159.33 µs](https://github.com/http-arena/HttpArena/pull/1878#issuecomment-7537923942).
  Neither comparison isolates one threshold. Check fragmented uploads and slow readers before raising either.
- Rejected adaptive 8–64 KiB reads. Mixed-size HTTP and HTTPS p99 rose with little CPU change.
  Shrinking to 256 bytes after short requests also split a subsequent 1 KiB head across reads.
- Rejected detaching small buffered input into strings. The gain disappeared on repetition and a
  wrapper forwarding `isBuffered` broke the second pipelined POST. Direct short reads already
  used one write. Skipping the size clamp slowed 64 KiB bodies by 5%.
- Use Unix seconds for the built-in wall clock. Read custom clocks on every response, including
  errors. Six TCP pairs saved 7.89% mixed CPU but saturated GET p99 rose. Reusing the GMT date
  within a second cut in-memory exchange time by 7.16% on changing lengths and little on identical replies.
  Retaining seconds instead of a date object saved 1.38 MiB across 4096 writers.
- Keep encoded response heads local to the connection. Sharing by weak reference lost five of six
  mixed TCP pairs. Caching status lines gave no TCP gain. Storing encoded fields on `Headers`
  helped only reused objects and slowed fresh headers. Include fresh, shared and cloned responses.

### Gzip responses

- Finish gzip on a short `BodyReader\Bytes` read. A full 8192-byte read or a short read from another
  source still needs an EOF check. This saved 4.64% CPU on seven JSON templates in memory.
  Join a ready first chunk to its head when each fits in 8 KiB. If the writer re-encodes a
  chunked head to close the connection, discard the earlier buffering decision. Encoding can
  suspend. Send the final head even if the first read fails. Four Arena pairs gained
  13.85% throughput at the paired median with a reconnect every 25 requests.
- Allocate the compressor after the first read. Heap while waiting fell from 282 to 18 KiB per
  reader, at 1.58% more CPU on the JSON mix. After compression starts it still takes about 282 KiB.
- Rejected a smaller deflate window for short strings. It saved 64 KiB only during the read.
  Lowering zlib memory level from 8 to 6 or 5 saved 96 or 112 KiB per live context but raised CPU
  for 256 KiB of high-entropy data from 5.51 to 9.54 or 11.93 ms and slightly enlarged output.
- Rejected grouped header edits (+9.8% CPU), caching derived fields (+21.4%) and returning the
  original `Headers` on an absent removal (+2.45% on a repeat). Last-encoding reuse won only
  three of six pairs. An exact `gzip` shortcut misses `gzip, br`. Caching chunked heads added
  6.5 MiB for 4096 writers and 2.73% CPU. A worker cache retained fields across connections.

## Workers and tail latency

### Worker count at a fixed request rate

At `76461b5` on Linux x86_64, one, two and four workers on dedicated vCPUs each sustained
10k GET/s over 1024 connections. CPU rose from 62.55 to 68.52 to 72.76 µs/reply. Summed PSS
rose from 59.5 to 90.7 to 141.8 MiB. Two workers gave the best actual-send p99 in two passes
(0.414, 0.247 and 0.301 ms). At saturation on Docker arm64 with 4096 mixed clients,
one, two and four dedicated vCPUs served 51k, 109k and 229k replies/s at `a9bc752`.
Sharing one vCPU between four workers lost two of three pairs and tied the third.
Size for peak demand and the busiest worker. Compare CPU at equal offered load.

### How much does the keep-alive connection split matter?

Keep `SO_REUSEPORT`. Linux assigns connections, and requests on each stay with that worker.
With 1024 clients and 64 workers, the busiest held 25–31 sockets and the lightest 5–9 across
ten complete snapshots. At 31,250 GET/s split over two dedicated vCPUs, going from 16/16 to
24/8 connections raised scheduled p99 in four of six pairs. At 28/4 the busy worker used a
median 96% of a CPU. A balanced split also produced a 603 ms outlier.

A [round-robin acceptor](https://github.com/http-arena/HttpArena/pull/1976#issuecomment-7731514656)
reduced scheduled p99 on Arena but doubled the ramp to a million connections (152 → 302 s,
including intermediate windows). The profile order changed between jobs. Locally the acceptor
cost more CPU and raised median p99.9 at the higher rate. Without turnover, least connections
made the same assignments. The cluster was removed in `758275ef`. Check per-worker demand
and connection churn before revisiting distribution.

### Worker placement in latency-1m

[zrk 2.3.0](https://github.com/zoxy-io/zrk/blob/v2.3.0/src/connection.zig) times from scheduled
send. One late reply delays later sends on that connection. At 994,086 replies/s with 1024 sockets
and depth one, mean time in flight was at most 1024 / 994,086 seconds (1.03 ms). The
[recorded mean](https://github.com/vudaltsov/HttpArena/blob/86ff4c9001ebea7071c22045571ac2168dda4813/site/data/results/thesis-http-server.json#L189-L213)
was 29.513 ms. At least 28.48 ms was schedule backlog on average. This bound applies to the mean.

- In [PR 1976](https://github.com/http-arena/HttpArena/pull/1976#issuecomment-7721222521),
  [pinning workers](https://github.com/http-arena/HttpArena/pull/1976#issuecomment-7729306670)
  changed p99 from 1326 to 1652 ms at nearly unchanged CPU per reply. On `connections-1m`
  p99 fell from 632 to 302 µs. Neither run recorded individual worker CPU, waits or GC pauses.
- On two Ryzen cores without SMT, pinning cut median summed runnable wait from 2553 to 5 ms
  over 20 s at 62,500 GET/s. Scheduled p99 fell from 1960 to 192 µs but p99.9 and CPU rose.
  GC ran zero times. At 31,250 GET/s p99 fell 28% at the paired median. Six pairs per rate,
  with exclusive host access unconfirmed at the end. The Arena host had 64 logical CPUs on 32 cores.
- Set affinity in the launcher using the allowed CPU IDs, which can have gaps. Compare pinned
  and unpinned at the same load and test order. Record per-worker accepts, CPU, migrations,
  runnable wait (`/proc/<pid>/schedstat`), `gc_status()`, client lag, p99 and p99.9.
  Merge worker histograms before taking percentiles. See [worker placement](README.md#worker-placement).

## Memory at high concurrency

At `f09c601` the default 128 MiB PHP limit exhausted a worker with 32k delay clients and four
workers. With a higher limit, allocator peaks reached 172–182 MiB each. In a separate 8000-client
run, live heap returned to 11.2 MiB after disconnect but the allocator retained 234–236 MiB.
Measure live heap, allocator peak, PSS and cgroup memory separately.

- Release the completed head and consumed input before waiting. At 4096 connections, combined
  changes from `b2595f9` to `5983b2a` cut live heap from 151 to 106 MiB with a 4 KB Cookie
  and from 120 to 113 MiB with a short Cookie. Removing listener permits, the remaining-count
  closure and the bound handler saved about 460, 408 and 784 bytes per idle connection respectively.
- Four-worker Docker arm64 comparisons (`b2595f9` to `47857e5`) lowered container peaks in all
  14 pairs across delay, baseline, compressed JSON and pipelines. Baseline throughput rose from
  222k to 236k replies/s but median p99 rose from 31.6 to 38 ms. Check both.

### Cycle collection on idle HTTP connections

The old `a29cf8b0` probe deliberately marked the live graph as a possible root. With 15,625
connections, repeated forced passes took 338 ms at the median and collected nothing. Task and
stream ownership changed in `28e917d0`, `185abedd` and `d1c79ac6`. The measurements below
use a different root set and cannot quantify the speedup from those changes.

At `98c9a537` on Docker arm64, one pinned PHP 8.6.0 worker with tracing JIT served a two-byte
plaintext reply. A separate client checked a GET on every socket before and after the trial.
With automatic GC off, an independent task triggered by a control pipe called `gc_collect_cycles()`
after each step, then yielded once and collected again. The table times only the first collection
after each step, excluding the operation itself. Each row gives medians over three fresh workers
with 11 rounds each. All passes collected zero cycles.

| Open sockets | Live PHP heap | Control wake only | GET on existing socket | Open one more and GET | Close it |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 64 | 4.4 MiB | 0.012 ms | 0.033 ms | 0.058 ms | 0.044 ms |
| 1024 | 26.4 MiB | 0.18 ms | 0.42 ms | 0.65 ms | 0.60 ms |
| 4096 | 97.0 MiB | 0.53 ms | 2.14 ms | 3.91 ms | 3.76 ms |
| 15,625 | 356.7 MiB | 5.52 ms | 18.22 ms | 25.57 ms | 28.76 ms |

With automatic GC on in fresh workers, opening 15,625 connections triggered seven collections.
In three runs per size and workload, `gc_status()` recorded no further collections during 10k
sequential GETs rotating over 16 sockets, even when replacing a socket every tenth GET.
Measure actual pauses over longer sessions with application allocations before attributing p99 to GC.
See [ownership across waits](../../agents/fibers.md#ownership-across-waits-and-cycle-collection).

Keep the connection task. Releasing it between requests saved heap (377 → 85 MiB in the old
15,625-client probe) but omitted idle deadlines and overran the client schedule. An earlier
restart-on-read prototype lost 20–23% throughput and listener scope. Any retry must preserve
events, cancellation, shutdown, disconnect checks, buffered TLS and pipelined input.

## Static file responses

### Static file validators and byte ranges

Use metadata for large-file validators and seek to the requested range on the same open file.
Hashing a sparse 128 MiB file took about a second before HEAD or a 4 KiB suffix GET could finish.
A 256 KiB content budget used about 361 KiB of heap with metadata for a 160-file rotation.
See [Static files](README.md#static-files) for validator lifetime and replacement rules.

With 32 clients rotating through 20 Arena files, 16 KiB reads raised median TLS throughput
from 8272 to 11,236 replies/s and cut CPU from 121 to 89 µs/reply in six comparisons.
A stalled download held 8 KiB more heap than with 8 KiB reads. Rejected 32 and 64 KiB reads
despite higher TLS throughput. Blocked clients held 40–44 or 102–110 KiB more and small-file
TLS p99 rose from 6.24 to 8.46 ms at 64 KiB. One early 64 KiB test ended in unexplained EOF.

### Slow readers and TCP send queues

The [Arena slow-read run](https://github.com/http-arena/HttpArena/pull/1976#issuecomment-7773297263)
hit 4 GiB. In a smaller Linux x86_64 test, two workers from the
[locked entry](https://github.com/vudaltsov/HttpArena/tree/910b368c34e7ece4c56a8d59c1714dd13ee98392/frameworks/thesis-http-server)
served 512 copies of a 300 KiB file. Clients in another cgroup read one byte/s for three seconds,
then drained and verified each body. Values below are MiB. The cgroup total includes socket memory.

| State | PHP heap | TCP send queues | cgroup `sock` | `memory.current` | Completed writes |
| --- | ---: | ---: | ---: | ---: | ---: |
| Fast readers | 17.45 | 0 | 0 | 54.5 | 512 |
| Slow readers | 17.45 | 90 | 92 | 147.5 | 512 |
| Same sockets after draining | 17.45 | 0 | 0 | 55.3 | 512 |
| Slow, `tcp_notsent_lowat` 16 KiB | 25.60 | 26.75 | 28 | 88.3 | 0 |

- Once the kernel accepted a write, a 100 ms write timeout made no difference. After 30 s
  the idle close still left 92 MiB in `FIN_WAIT1`. Draining released it.
- When a write actually expires, `539b52f7` requests a TCP reset with ext-sockets. On Linux
  arm64 a stalled 16 MiB transfer with a 250 ms timeout left about 2.5 MB queued on TCP
  and 4.2 MB on TLS with ordinary close, zero with reset. Clients can receive a partial response.
- The [namespace setting](README.md#slow-readers) matched the socket charge of listener-level
  `TCP_NOTSENT_LOWAT`. A 32 KiB `tcp_wmem` maximum also reduced it to 26 MiB. Both moved
  work back into PHP. The threshold can be exceeded. The 16 KiB listener trials changed fast
  loopback throughput by −1.93% to +1.39%. Only the listener setting had throughput controls.
  Rejected a public listener option unless different listeners need different thresholds.
  PHP 8.6.0 interpreted numeric option 25 as `SO_BINDTODEVICE` even at `SOL_TCP` in the probe.

### Moving the range read to a worker

One blocking read stalls other connections even with pacing. On Docker arm64, overlap a two-byte
GET with a 4 KiB suffix read and inject 20 ms into that read. Over 500 pairs per case, moving
the read to a persistent worker cut small-GET p99 from 33.76 to 5.34 ms on overlay and 42.38
to 13.62 ms on virtiofs. Without a stall, overlay p99 rose from 0.75 to 1.54 ms.
These were warm files. Lookup, open and stat stayed on the event loop.

### One group-owned file worker

The [probe](../../ideas/file-worker/probe.php) keeps a descriptor per handle across atomic
replacement. Cancellation drains a pending reply before releasing the handle. For a warm 4 MiB
file without HTTP, direct/worker medians were 2.04/19.97 ms with 4 KiB chunks, 1.54/3.54 ms
at 64 KiB and 1.46/2.93 ms at 256 KiB. Larger chunks amortize IPC but increase cancellation
drain. Measure queueing and small GETs alongside full downloads before adding workers.

### Native file-to-socket copy in PHP 8.6

On Linux, [PHP 8.6.0](https://github.com/php/php-src/blob/php-8.6.0/main/io/php_io_copy_linux.c)
can use `sendfile` for `stream_copy_to_stream()`. A nonblocking 4 MiB probe transferred
156,672 bytes. A full Unix socket returned `false` with no stream error. Resolve backpressure
and progress accounting before use. Preserve the descriptor, per-reader offsets, exclusive writes,
deadlines and close on partial failure. See [file I/O](../../ideas/http.md#deferred-file-io-for-static-responses).
