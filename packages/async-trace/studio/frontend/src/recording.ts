type Location = { file: string; line: number };
type Failure = Location & { class: string; message: string };
type Payload =
  | { event: 'TaskCreated'; parent: number | null; daemon: boolean; name: string | null; limit: string | null; location: Location | null }
  | { event: 'TaskStarted' | 'TaskResumed' }
  | { event: 'TaskSuspended'; caller: (Location & { callee: string }) | null; target: number | null }
  | { event: 'TaskCancellationRequested'; cause: string; by: number | null }
  | { event: 'TaskBodyEnded'; error: Failure | null }
  | { event: 'TaskEnded'; outcome: 'Returned' | 'Failed' | 'Cancelled'; error: Failure | null };

export type Entry = Payload & { taskId: number; at: bigint; number: number; index: number; json: string };
export const ms = (at: number | bigint) => Number(at) / 1_000_000;

export type Task = {
  id: number; parent: number | null; roles: string[]; name: string | null; location: Location | null;
  history: Entry[]; spans: { start: Entry; end?: Entry }[];
};

export class Recording {
  events: Entry[] = [];
  tasks = new Map<number, Task>();
  startedAt = '';
  private lines = 0;

  append(text: string) {
    for (const line of text.split(/\r?\n/)) {
      if (!line.trim()) continue;
      this.lines++;
      try {
        const row = JSON.parse(line);
        if (this.lines === 1) {
          if (row?.format !== 'thesis/async-trace' || row.version !== '0.1.0' || typeof row.startedAt !== 'string') {
            throw Error('Expected a thesis/async-trace 0.1.0 header');
          }
          this.startedAt = row.startedAt;
          continue;
        }
        if (typeof row?.at !== 'string' || !/^(0|[1-9][0-9]*)$/.test(row.at)) throw Error('Invalid event timestamp');
        const at = BigInt(row.at);
        if (at < (this.events.at(-1)?.at ?? 0n)
          || !Number.isSafeInteger(row.taskId) || row.taskId < 1) throw Error('Invalid event timestamp or task ID');
        switch (row.event) {
          case 'TaskEnded':
            if (!['Failed', 'Returned', 'Cancelled'].includes(row.outcome)) throw Error('Invalid task outcome');
            break;
          case 'TaskCreated':
            if (row.limit !== null && (typeof row.limit !== 'string' || !/^(0|-?[1-9][0-9]*)$/.test(row.limit))) {
              throw Error('Invalid task timeout');
            }
            break;
          case 'TaskStarted': case 'TaskResumed': case 'TaskSuspended':
          case 'TaskCancellationRequested': case 'TaskBodyEnded': break;
          default: continue;
        }
        const entry: Entry = { ...row, at, json: line, number: this.lines - 1, index: this.events.length };
        let task = this.tasks.get(entry.taskId);
        if (!task) {
          task = { id: entry.taskId, parent: null, roles: [], name: null, location: null, history: [], spans: [] };
          this.tasks.set(entry.taskId, task);
        }
        if (entry.event === 'TaskCreated') {
          task.name = entry.name ?? null;
          task.parent = entry.parent;
          task.roles = [];
          if (entry.parent === null) task.roles.push('root');
          if (entry.daemon === true) task.roles.push('daemon');
          task.location = entry.location;
        }
        this.events.push(entry);
        task.history.push(entry);
        if (entry.event !== 'TaskCancellationRequested') {
          const previous = task.spans.at(-1);
          if (previous) previous.end = entry;
          if (entry.event !== 'TaskEnded') task.spans.push({ start: entry });
        }
      } catch (error) {
        throw Error('Line ' + this.lines + ': ' + (error instanceof Error ? error.message : 'Invalid record'));
      }
    }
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
    case 'TaskSuspended': return e.caller;
    case 'TaskEnded': case 'TaskBodyEnded': return e.error;
  }
}

export function taskRef(id: number, tasks: Map<number, Task>) {
  return (tasks.get(id)?.roles.includes('daemon') ? 'D' : 'T') + id;
}

export function taskLabel(id: number, tasks: Map<number, Task>) {
  const ref = taskRef(id, tasks);
  const name = tasks.get(id)?.name;
  return name && name !== ref ? ref + ' · ' + name : ref;
}

export function describeEvent(e: Entry, tasks: Map<number, Task>) {
  switch (e.event) {
    case 'TaskCreated': case 'TaskStarted': return eventLocation(e, tasks) ? '' : 'Location unavailable';
    case 'TaskCancellationRequested': return e.cause + (e.by === null ? '' : ' · requested by ' + taskLabel(e.by, tasks));
    case 'TaskSuspended': return [e.target === null ? null : 'Join ' + taskLabel(e.target, tasks), e.caller?.callee].filter(Boolean).join(' · ') || 'Suspended';
    case 'TaskBodyEnded': case 'TaskEnded': {
      const result = e.event === 'TaskEnded' ? e.outcome : 'Body ended';
      return e.error ? result + ' · ' + e.error.class + ': ' + e.error.message : result;
    }
    case 'TaskResumed': return 'Resumed after suspension';
  }
}
