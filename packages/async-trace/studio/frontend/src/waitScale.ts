import type { Entry } from './recording';

export function sharedWaits(events: Entry[], duration: number) {
  const gaps: { start: number; end: number }[] = [];
  const awake = new Set<number>();
  const waiting = new Set<number>();
  let previous = 0;
  function finishInterval(end: number) {
    if (awake.size === 0 && waiting.size > 0 && end - previous >= 20_000_000) {
      gaps.push({ start: previous, end });
    }
    previous = end;
  }
  for (const entry of events) {
    finishInterval(entry.at);
    switch (entry.event) {
      case 'TaskCreated':
      case 'TaskStarted':
      case 'TaskResumed':
        waiting.delete(entry.id);
        awake.add(entry.id);
        break;
      case 'TaskBodyEnded':
      case 'TaskSuspended':
        awake.delete(entry.id);
        waiting.add(entry.id);
        break;
      case 'TaskEnded':
        awake.delete(entry.id);
        waiting.delete(entry.id);
        break;
    }
  }
  finishInterval(duration);
  return gaps;
}

// Between two knots both clocks advance linearly. Outside the folded gaps they advance equally.
export function waitScale(gaps: ReturnType<typeof sharedWaits>) {
  const real = [0], display = [0];
  let removed = 0;
  for (const { start, end } of gaps) {
    const left = start - removed;
    real.push(start, end);
    display.push(left, left + 1_000_000);
    removed += end - start - 1_000_000;
  }

  function convert(time: number, from: number[], to: number[]) {
    let low = 0, high = from.length;
    while (low + 1 < high) {
      const mid = Math.floor((low + high) / 2);
      if (from[mid] <= time) low = mid;
      else high = mid;
    }
    if (high === from.length) return to[low] + time - from[low];
    return to[low] + (time - from[low]) / (from[high] - from[low]) * (to[high] - to[low]);
  }
  return {
    display: (time: number) => convert(time, real, display),
    real: (time: number) => convert(time, display, real),
  };
}
