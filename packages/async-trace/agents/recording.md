# Recording and HTML export

## Starting and stopping a recording

- Capture the start location inside each public tracing function, where the immediate caller is the application.
- Keep the `Tracing` handle returned by `startTracing()` active even when the caller discards it.
  Detach its observer before closing the stream.
- When the callback returns or throws, the recorder saves a private HTML snapshot with PHP snippets from the working
  directory beside the JSONL. The viewer reads the embedded recording once. A recorder stopped before its first
  event produces empty JSONL and opens the empty timeline.

## Files, locks and path mapping

- The recorder creates `./var/traces/.gitignore` with a single `*` line when it creates its default directory.
  Create the ignore file exclusively so concurrent recorders preserve existing Git rules.
- Hold each JSONL file lock, including for timestamped recordings, until the HTML export finishes.
  Concurrent recorders use separate JSONL files and publish to the same HTML path.
- Resolve relative paths from the PHP working directory. A trailing slash (including the default `var/traces/`)
  appends the script-derived name. Apply history mode to the chosen base path before appending `.jsonl` and `.html`.
- Capture the path map when recording starts. Show the local JSONL path first, then the host path if it differs.
  Use host paths for Studio and editor links and their tooltips.
  Keep recorded paths for file access, JSONL and snippet lookup.
  The journal link already uses the browser’s local path.

## Export at shutdown

- The recorder creates the HTML snapshot automatically. At shutdown it runs its private snapshot worker
  for each active JSONL in a separate PHP process and prints the absolute JSONL path if export fails.
  PHP can skip destructors on fatal errors. Exporting in the dying process can exhaust memory
  and change its exit status.
- A suspended fiber can run its `finally` block after the shutdown handler, so finishing twice must be safe.
  Every process closes its own stream. Only the process that opened the recording prints the path or saves the snapshot.
- Load `HtmlRecording` when the first recording opens. Loading it at shutdown can exhaust the remaining memory.
- Active recordings share a five-second shutdown deadline. The parent owns the temporary file and publishes it
  after the worker confirms completion through a private pipe. Composer bootstrap code can print to stdout,
  and ignoring `SIGCHLD` can discard the child's exit status.
- After renaming the snapshot, unlinking its former path would replace the fatal error in `error_get_last()`.
  A caller's error handler may throw on a closed stderr even under `@`. Reporting must preserve the program's exit.
