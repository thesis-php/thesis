type Location = { file: string; line: number };
type Failure = Location & { class: string; message: string };
type Payload =
  | { event: 'TaskCreated'; parent: number | null; name: string | null; location: Location | null }
  | { event: 'TaskStarted' | 'TaskResumed' }
  | { event: 'TaskSuspended'; caller: (Location & { callee: string }) | null; target: number | null }
  | { event: 'TaskCancellationRequested'; cause: string; by: number | null }
  | { event: 'TaskBodyEnded'; error: Failure | null }
  | { event: 'TaskEnded'; outcome: 'Returned' | 'Failed' | 'Cancelled'; error: Failure | null };

export type Entry = Payload & { id: number; at: number; index: number };
export const ms = (at: number) => at / 1_000_000;

type Task = {
  id: number; parent: number | null; name: string; location: Location | null;
  history: Entry[]; spans: { start: Entry; end: number }[];
};

export class Recording {
  events: Entry[] = [];
  tasks = new Map<number, Task>();
  start = '';
  private lines = 0;

  append(text: string) {
    for (const line of text.split(/\r?\n/)) {
      if (!line.trim()) continue;
      this.lines++;
      try {
        const row = JSON.parse(line);
        if (this.lines === 1) {
          if (row?.format !== 'thesis/async-trace' || row.version !== 2 || typeof row.start !== 'string') {
            throw Error('Expected a thesis/async-trace v2 header');
          }
          this.start = row.start;
          continue;
        }
        if (!Number.isSafeInteger(row?.at) || row.at < (this.events.at(-1)?.at ?? 0)
          || !Number.isSafeInteger(row.id) || row.id < 1) throw Error('Invalid event timestamp or task ID');
        switch (row.event) {
          case 'TaskEnded':
            if (!['Failed', 'Returned', 'Cancelled'].includes(row.outcome)) throw Error('Invalid task outcome');
            break;
          case 'TaskCreated': case 'TaskStarted': case 'TaskResumed': case 'TaskSuspended':
          case 'TaskCancellationRequested': case 'TaskBodyEnded': break;
          default: continue;
        }
        const entry: Entry = { ...row, index: this.events.length };
        let task = this.tasks.get(entry.id);
        if (!task) {
          task = { id: entry.id, parent: null, name: '#' + entry.id, location: null, history: [], spans: [] };
          this.tasks.set(entry.id, task);
        }
        if (entry.event === 'TaskCreated') {
          task.name = entry.name ?? task.name;
          task.parent = entry.parent;
          task.location = entry.location;
        }
        this.events.push(entry);
        task.history.push(entry);
        if (entry.event !== 'TaskCancellationRequested') {
          const previous = task.spans.at(-1);
          if (previous) previous.end = entry.at;
          if (entry.event !== 'TaskEnded') task.spans.push({ start: entry, end: Infinity });
        }
      } catch (error) {
        throw Error('Line ' + this.lines + ': ' + (error instanceof Error ? error.message : 'Invalid record'));
      }
    }
  }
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

export function describeEvent(e: Entry, tasks: Map<number, Task>) {
  const name = (id: number) => tasks.get(id)?.name ?? '#' + id;
  switch (e.event) {
    case 'TaskCreated': return e.location ? e.location.file + ':' + e.location.line : 'Location unavailable';
    case 'TaskCancellationRequested': return e.cause + (e.by === null ? '' : ' · requested by ' + name(e.by));
    case 'TaskSuspended': return [e.target === null ? null : 'Join ' + name(e.target), e.caller?.callee, e.caller && e.caller.file + ':' + e.caller.line].filter(Boolean).join(' · ') || 'Suspended';
    case 'TaskBodyEnded': case 'TaskEnded': {
      const result = e.event === 'TaskEnded' ? e.outcome : 'Body ended';
      return e.error ? result + ' · ' + e.error.class + ': ' + e.error.message + ' · ' + e.error.file + ':' + e.error.line : result;
    }
    case 'TaskStarted': return 'Started executing';
    case 'TaskResumed': return 'Resumed after suspension';
  }
}
