# Kafka consumers

## Consumer positions

- Each assignment and each seek creates a new cursor for the partition. Fetch responses, buffered deliveries
  and autocommit check the same cursor. A seek drops pending progress for that partition and leaves commits
  already sent alone. Cancel a pending Fetch and close its connection so the next Fetch does not wait for
  `maxWait`. Leave a fetcher blocked on delivery alone since it may be delivering another partition.
- The decoder yields only records and throws on failure. Queue a decompression limit error as a separate
  `PartitionFailure` after earlier deliveries so the reader gets those batches first. Pause the cursor
  until seek or reassignment. Only a verified batch gives a safe next offset. A checksum failure ends the consumer.

## Consumer groups

- Track continuous ownership for explicit commits. A member can regain a partition after another member
  advanced its offset. Reject the old records even then, but keep records of retained partitions valid.
  Check every record after taking the commit lock, before grouping by partition. Use weak keys so tracking
  does not keep records alive.
- Wait for each periodic autocommit before starting the next interval. Spawning a task per tick would
  queue commits behind a slow coordinator.
- In rebalance tests, a member that must read after joining needs data in every partition it can get.
  Range sorts dynamic members by member ID, so join order does not determine the assignment.
- Keep the member ID from both `MemberIDRequired` and a successful join. A dynamic member can close
  while the coordinator holds its first join. A static member gets its ID on success and never sends
  LeaveGroup. Fencing ends the old member's session.
- The coordinator lookup and retries share the request's time budget. Invalidate only the `Once`
  that failed. A concurrent heartbeat or commit may already have found a replacement.
- Start heartbeats before resolving offsets. A rebalance cancels startup as well as fetching.
  The leader tracks every subscribed topic, even when no member owns a partition of it.
  Keep missing topics in the periodic refresh so a recreated topic can trigger a new assignment.
- Each group consumer owns a cluster. Close its Group connections after sync because they would sit idle
  until the next rebalance and could go half-open. Close Fetch connections after stopping the fetch loops.
  A broker can hold a cancelled Fetch for `maxWait`, delaying the next generation on that connection.
  Rotate the first partition per broker because a single partition can fill `maxBytes`.
