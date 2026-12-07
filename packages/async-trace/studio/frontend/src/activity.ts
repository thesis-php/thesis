import type { Entry } from './recording';

export type Burst = { first: Entry; last: Entry };

export function activity(events: Entry[], duration: bigint) {
  const bursts: Burst[] = [];
  // A gap of 20 ms usually separates independent wakeups. Bound the overview on long traces.
  const gap = duration / 10000n > 20_000_000n ? duration / 10000n : 20_000_000n;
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

export function clockLabel(time: number | bigint) {
  const at = Number(time);
  return at >= 1e9 ? (at / 1e9).toFixed(3) + ' s' : Number((at / 1e6).toFixed(3)) + ' ms';
}

export function overviewTone(entry: Entry) {
  if (entry.event === 'TaskEnded') {
    if (entry.outcome === 'Failed') return 'failed';
    if (entry.outcome === 'Cancelled') return 'cancelled';
  }
  if (entry.event === 'TaskBodyEnded' && entry.error) return 'failed';
  if (entry.event === 'TaskCancellationRequested') return 'cancelled';
}

export function histogram(events: Entry[], duration: number, count: number, coordinate: (entry: Entry) => number) {
  const bins = Array.from({ length: count }, () => ({ count: 0, tone: '', first: -1 }));
  let peak = 1;
  for (const e of events) {
    const bin = bins[Math.min(count - 1, Math.floor(coordinate(e) / duration * count))];
    if (!bin.count) bin.first = e.index;
    bin.count++;
    peak = Math.max(peak, bin.count);
    const tone = overviewTone(e);
    if (tone && (tone === 'failed' || !bin.tone)) bin.tone = tone;
  }
  return bins.map(bin => ({ ...bin, height: Math.log1p(bin.count) / Math.log1p(peak) * 100 }));
}
