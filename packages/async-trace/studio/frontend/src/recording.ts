type Location = { file: string; line: number };
type Failure = Location & { class: string; message: string };
type Payload =
  | { event: 'TaskCreated'; parent: number | null; daemon: boolean; label: string | null; limit: string | null; location: Location | null }
  | { event: 'TaskStarted' | 'TaskResumed' }
  | { event: 'TaskSuspended'; callSite: (Location & { function: string; class: string | null }) | null; target: number | null }
  | { event: 'TaskCancellationRequested'; cause: string; by: number | null }
  | { event: 'TaskBodyEnded'; error: Failure | null }
  | { event: 'TaskEnded'; outcome: 'Returned' | 'Failed' | 'Cancelled'; error: Failure | null };

export type Entry = Payload & { taskId: number; at: bigint; number: number; index: number; json: string };
export const ms = (at: number | bigint) => Number(at) / 1_000_000;

export type Task = {
  id: number; parent: number | null; daemon: boolean; label: string | null; location: Location | null;
  history: Entry[]; spans: { start: Entry; end?: Entry }[];
};

export function readRecording(text: string) {
  const events: Entry[] = [];
  const taskById = new Map<number, Task>();
  let startedAt = '';
  let lineNumber = 0;
  for (const line of text.split(/\r?\n/)) {
    if (!line.trim()) continue;
    lineNumber++;
    try {
      const row = JSON.parse(line);
      if (lineNumber === 1) {
        if (row?.format !== 'thesis/async-trace' || row.version !== '0.1.0'
          || typeof row.startedAt !== 'string' || row.startedAt === '') {
          throw Error('Expected a thesis/async-trace 0.1.0 header');
        }
        startedAt = row.startedAt;
        continue;
      }
      if (typeof row?.at !== 'string' || !/^(0|[1-9][0-9]*)$/.test(row.at)) throw Error('Invalid event timestamp');
      const at = BigInt(row.at);
      if (at < (events.at(-1)?.at ?? 0n)
        || !Number.isSafeInteger(row.taskId) || row.taskId < 1) throw Error('Invalid event timestamp or task ID');
      switch (row.event) {
        case 'TaskEnded':
          if (!['Failed', 'Returned', 'Cancelled'].includes(row.outcome)) throw Error('Invalid task outcome');
          break;
        case 'TaskCreated':
          if (row.label !== null && (typeof row.label !== 'string' || row.label === '')) throw Error('Invalid task label');
          if (row.limit !== null && (typeof row.limit !== 'string' || !/^(0|-?[1-9][0-9]*)$/.test(row.limit))) {
            throw Error('Invalid task timeout');
          }
          break;
        case 'TaskStarted': case 'TaskResumed': case 'TaskSuspended':
        case 'TaskCancellationRequested': case 'TaskBodyEnded': break;
        default: continue;
      }
      const entry: Entry = { ...row, at, json: line, number: lineNumber - 1, index: events.length };
      events.push(entry);
      let task = taskById.get(entry.taskId);
      if (!task) {
        task = { id: entry.taskId, parent: null, daemon: false, label: null, location: null, history: [], spans: [] };
        taskById.set(entry.taskId, task);
      }
      appendTaskEvent(task, entry);
    } catch (error) {
      throw Error('Line ' + lineNumber + ': ' + (error instanceof Error ? error.message : 'Invalid record'));
    }
  }
  return { startedAt, events, taskById };
}

function appendTaskEvent(task: Task, entry: Entry) {
  if (entry.event === 'TaskCreated') {
    task.label = entry.label;
    task.parent = entry.parent;
    task.daemon = entry.daemon === true;
    task.location = entry.location;
  }
  task.history.push(entry);
  if (entry.event !== 'TaskCancellationRequested') {
    const previous = task.spans.at(-1);
    if (previous) previous.end = entry;
    if (entry.event !== 'TaskEnded') task.spans.push({ start: entry });
  }
}

// Format the recorded tokens directly so numeric values and string escapes stay exact.
export function formatEventJson(json: string) {
  let indent = '';
  return json.replace(/"(?:\\.|[^"\\])*"|\{\s*\}|\[\s*\]|[{}\[\],:]|\s+/g, token => {
    if (token.startsWith('"')) return token;
    if (token === '{' || token === '[') {
      indent += '  ';
      return token + '\n' + indent;
    }
    if (token === '}' || token === ']') {
      indent = indent.slice(2);
      return '\n' + indent + token;
    }
    if (token === ',') return ',\n' + indent;
    if (token === ':') return ': ';
    return token.trim().replace(/\s+/g, '');
  });
}

export function phase(e?: Entry) {
  switch (e?.event) {
    case 'TaskCreated': return 'Created';
    case 'TaskStarted': case 'TaskResumed': return 'Running';
    case 'TaskSuspended': return 'Suspended';
    case 'TaskBodyEnded': return 'Body ended';
    case 'TaskEnded': return e.outcome;
    default: return 'Pending';
  }
}

export function eventLocation(e: Entry, tasks: Map<number, Task>) {
  switch (e.event) {
    case 'TaskCreated': return e.location;
    case 'TaskStarted': return tasks.get(e.taskId)?.location;
    case 'TaskSuspended': return e.callSite;
    case 'TaskEnded': case 'TaskBodyEnded': return e.error;
  }
}

export function taskRef(id: number, tasks: Map<number, Task>) {
  return (tasks.get(id)?.daemon ? 'D' : 'T') + id;
}

export function taskLabel(id: number, tasks: Map<number, Task>) {
  const ref = taskRef(id, tasks);
  const label = tasks.get(id)?.label;
  return label && label !== ref ? ref + ' · ' + label : ref;
}

export function describeEvent(e: Entry, tasks: Map<number, Task>) {
  switch (e.event) {
    case 'TaskCreated': return e.parent !== null ? taskRef(e.parent, tasks) + ' created ' + taskRef(e.taskId, tasks)
      : e.location ? '' : 'Location unavailable';
    case 'TaskStarted': return eventLocation(e, tasks) ? '' : 'Location unavailable';
    case 'TaskCancellationRequested': return e.cause + (e.by === null ? '' : ' · requested by ' + taskLabel(e.by, tasks));
    case 'TaskSuspended': return e.target != null ? 'Join ' + taskLabel(e.target, tasks) : e.callSite ? callName(e.callSite) : 'Suspended';
    case 'TaskEnded': return e.error ? e.error.class + ': ' + e.error.message : '';
    case 'TaskBodyEnded': return e.error ? 'Body ended · ' + e.error.class + ': ' + e.error.message : 'Body ended';
    case 'TaskResumed': return 'Resumed after suspension';
  }
}


function callName(site: { function: string; class: string | null }): string {
  if (site.function.startsWith('{closure')) return site.function.replace(/@anonymous\x00.*:\d+\$[0-9a-f]+/s, '@anonymous');
  return site.class ? site.class.split('\0')[0] + '::' + site.function : site.function;
}
