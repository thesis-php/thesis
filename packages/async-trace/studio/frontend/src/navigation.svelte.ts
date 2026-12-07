import type { Entry } from './recording';
import { readToggle, savePreference } from './preferences';

type AxisMode = 'event' | 'compressed' | 'time';

export function createNavigation(options: {
  readonly events: Entry[];
  readonly visibleEvents: Entry[];
  readonly speed: number;
  stopFollowing(): void;
  axisChanged(): void;
  scrollJournal(index: number): void;
}) {
  let selected = $state(0);
  let position = $state(-1);
  let cursor = $state(0);
  let playing = $state(false);
  let axisMode = $state<AxisMode>(readToggle('thesis-trace-by-event', true) ? 'event'
    : readToggle('thesis-trace-compress-waits', true) ? 'compressed' : 'time');
  let byEvent = $derived(axisMode === 'event');
  $effect(() => savePreference('thesis-trace-compress-waits', axisMode !== 'time', true));
  $effect(() => savePreference('thesis-trace-by-event', byEvent, true));
  function coordinate(entry: Entry) {
    return byEvent ? entry.index : Number(entry.at);
  }
  function changeAxis(mode: AxisMode) {
    if (mode === axisMode) return;
    const unitsChanged = byEvent !== (mode === 'event');
    axisMode = mode;
    options.axisChanged();
    if (!unitsChanged) return;
    pause();
    cursor = options.events[position] ? coordinate(options.events[position]) : 0;
    setView(0, duration);
  }
  let elapsed = $derived(options.events.at(-1)?.at ?? 0n);
  let duration = $derived.by(() => {
    if (byEvent) return Math.max(1, options.events.length - 1);
    const end = Number(elapsed);
    // Round the overview outwards so its last event stays inside the viewport.
    return end < elapsed ? end + 2 ** (Math.floor(Math.log2(end)) - 52) : Math.max(1, end);
  });
  let frame = 0;
  let viewStart = $state(0);
  let width = $state(1);
  let viewEnd = $derived(viewStart + width);
  let minWidth = $derived(Math.min(byEvent ? 1 : 1_000, duration));
  function setView(start: number, size: number) {
    width = Math.min(duration, Math.max(minWidth, size));
    viewStart = Math.max(0, Math.min(duration - width, start));
  }
  function zoom(factor: number) {
    const anchor = cursor >= viewStart && cursor <= viewEnd ? cursor : viewStart + width / 2;
    const size = Math.min(duration, Math.max(minWidth, width * factor));
    setView(anchor - size / 2, size);
  }
  function reveal(time: number) {
    if (time < viewStart || time > viewEnd) setView(time - width / 2, width);
  }
  function pause() {
    cancelAnimationFrame(frame);
    playing = false;
  }
  function move(value: number) {
    reveal(value);
    cursor = value;
    const index = byEvent ? Math.min(options.events.length - 1, Math.floor(value)) : options.events.findLastIndex(e => e.at <= value);
    if (index !== position) options.scrollJournal(index);
    position = index;
  }
  function seek(value: number) {
    options.stopFollowing();
    pause();
    move(value);
  }
  function inspect(entry: Entry) {
    options.stopFollowing();
    pause();
    position = entry.index;
    selected = entry.taskId;
    cursor = coordinate(entry);
    reveal(cursor);
    options.scrollJournal(entry.index);
  }
  function step(direction: number) {
    const next = direction > 0 ? options.visibleEvents.find(e => e.index > position) : options.visibleEvents.findLast(e => e.index < position);
    if (next) inspect(next);
  }
  function play() {
    options.stopFollowing();
    if (playing) return pause();
    if (cursor >= duration) move(0);
    playing = true;
    let last = performance.now();
    function tick(now: number) {
      move(Math.min(duration, cursor + (now - last) * options.speed * (byEvent ? 0.01 : 1_000_000)));
      last = now;
      if (cursor === duration) pause();
      else frame = requestAnimationFrame(tick);
    }
    frame = requestAnimationFrame(tick);
  }

  function recordingChanged(reset: boolean, full: boolean, follow: boolean) {
    if (reset) {
      pause();
      selected = options.events[0]?.taskId ?? 0;
      cursor = 0;
      position = options.events.length ? 0 : -1;
    }
    if (reset || full) setView(0, duration);
    if (!selected && options.events.length) selected = options.events[0].taskId;
    if (follow && options.events.length) move(coordinate(options.events.at(-1)!));
  }

  return {
    get selected() { return selected; },
    get cursor() { return cursor; },
    get position() { return position; },
    get playing() { return playing; },
    get byEvent() { return byEvent; },
    get axisMode() { return axisMode; },
    get elapsed() { return elapsed; },
    get duration() { return duration; },
    get viewStart() { return viewStart; },
    get viewEnd() { return viewEnd; },
    get width() { return width; },
    get minWidth() { return minWidth; },
    changeAxis, coordinate, setView, zoom, move, seek, inspect, step, play, pause, recordingChanged,
  };
}

export type Navigation = ReturnType<typeof createNavigation>;
