import recording from './catalog.ndjson?raw';

type Location = { file: string; line: number };
type Failure = Location & { class: string; message: string };
type Payload =
  | { event: 'TaskCreated'; parent: number | null; name: string; location: Location }
  | { event: 'TaskStarted' | 'TaskResumed' }
  | { event: 'TaskSuspended'; caller: (Location & { callee: string }) | null; target: number | null }
  | { event: 'TaskCancellationRequested'; cause: string; by: number | null }
  | { event: 'TaskBodyEnded'; error: Failure | null }
  | { event: 'TaskEnded'; outcome: 'Returned' | 'Failed' | 'Cancelled'; error: Failure | null };

export type Entry = Payload & { id: number; at: number; index: number };
const [header, ...lines] = recording.trim().split('\n');
const schema = JSON.parse(header);
if (schema.format !== 'thesis/async-trace' || schema.version !== 2) throw Error('Unsupported demo recording');
export const events: Entry[] = lines.map((line, index) => ({ ...JSON.parse(line), index }));
export const duration = events.at(-1)!.at;
export const ms = (at: number) => at / 1_000_000;

export const tasks = events.flatMap(entry => {
  if (entry.event !== 'TaskCreated') return [];
  const history = events.filter(e => e.id === entry.id);
  const changes = history.filter(e => e.event !== 'TaskCancellationRequested');
  const spans = changes.slice(0, -1).map((start, i) => ({ start, end: changes[i+1].at }));
  return [{ ...entry, history, spans }];
});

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

export function describe(e: Entry) {
  const name = (id: number) => tasks.find(t => t.id === id)?.name ?? '#' + id;
  switch (e.event) {
    case 'TaskCreated': return e.location.file + ':' + e.location.line;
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
