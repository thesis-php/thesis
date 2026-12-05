import type { Entry } from './recording';

export type Burst = { first: Entry; last: Entry };

export function activity(events: Entry[], duration: number) {
  const bursts: Burst[] = [];
  // A gap of 20 ms usually separates independent wakeups. Bound the overview on long traces.
  const gap = Math.max(20_000_000, duration / 10000);
  for (const entry of events) {
    let burst = bursts.at(-1);
    if (!burst || entry.at - burst.last.at > gap) {
      burst = { first: entry, last: entry };
      bursts.push(burst);
    }
    burst.last = entry;
  }
  return bursts;
}

export function clockLabel(at: number) {
  return at >= 1e9 ? (at / 1e9).toFixed(3) + ' s' : Number((at / 1e6).toFixed(3)) + ' ms';
}

export function histogram(events: Entry[], duration: number, count: number, coordinate: (entry: Entry) => number) {
  const bins = Array.from({ length: count }, () => ({ count: 0, tone: '', first: -1 }));
  let peak = 1;
  for (const e of events) {
    const bin = bins[Math.min(count - 1, Math.floor(coordinate(e) / duration * count))];
    if (!bin.count) bin.first = e.index;
    bin.count++;
    peak = Math.max(peak, bin.count);
    if ((e.event === 'TaskEnded' && e.outcome === 'Failed') || (e.event === 'TaskBodyEnded' && e.error)) bin.tone = 'failed';
    else if (!bin.tone && (e.event === 'TaskCancellationRequested' || (e.event === 'TaskEnded' && e.outcome === 'Cancelled'))) bin.tone = 'cancelled';
  }
  return bins.map(bin => ({ ...bin, height: Math.log1p(bin.count) / Math.log1p(peak) * 100 }));
}
