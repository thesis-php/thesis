import type { Entry } from './recording';

export function sharedWaits(events: Entry[], duration: bigint) {
  const gaps: { start: bigint; end: bigint }[] = [];
  const awake = new Set<number>();
  const waiting = new Set<number>();
  let previous = 0n;
  function finishInterval(end: bigint) {
    if (awake.size === 0 && waiting.size > 0 && end - previous >= 20_000_000n) {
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
        waiting.delete(entry.taskId);
        awake.add(entry.taskId);
        break;
      case 'TaskBodyEnded':
      case 'TaskSuspended':
        awake.delete(entry.taskId);
        waiting.add(entry.taskId);
        break;
      case 'TaskEnded':
        awake.delete(entry.taskId);
        waiting.delete(entry.taskId);
        break;
    }
  }
  finishInterval(duration);
  return gaps;
}

// Between two knots both clocks advance linearly. Outside the folded gaps they advance equally.
export function waitScale(gaps: { start: number; end: number; displayWidth?: number }[]) {
  const real = [0], display = [0];
  let removed = 0;
  for (const { start, end, displayWidth = 1_000_000 } of gaps) {
    const left = start - removed;
    real.push(start, end);
    display.push(left, left + displayWidth);
    removed += end - start - displayWidth;
  }

  function convert(time: number, from: number[], to: number[]) {
    if (time < 0) return time;
    let low = 0, high = from.length;
    while (low + 1 < high) {
      const mid = Math.floor((low + high) / 2);
      if (from[mid] <= time) low = mid;
      else high = mid;
    }
    if (high === from.length) return to[low] + (time - from[low]);
    return to[low] + (time - from[low]) / (from[high] - from[low]) * (to[high] - to[low]);
  }
  return {
    display: (time: number) => convert(time, real, display),
    real: (time: number) => convert(time, display, real),
  };
}
