<script lang="ts">
  import { tooltip } from './tooltip';
  import { onDestroy, onMount, tick } from 'svelte';
  import Check from '@lucide/svelte/icons/check';
  import ChevronDown from '@lucide/svelte/icons/chevron-down';
  import ChevronLeft from '@lucide/svelte/icons/chevron-left';
  import ChevronRight from '@lucide/svelte/icons/chevron-right';
  import Clock from '@lucide/svelte/icons/clock';
  import ClockFading from '@lucide/svelte/icons/clock-fading';
  import Columns4 from '@lucide/svelte/icons/columns-4';
  import Circle from '@lucide/svelte/icons/circle';
  import Diamond from '@lucide/svelte/icons/diamond';
  import ExclamationMark from '@lucide/svelte/icons/exclamation-mark';
  import Hand from '@lucide/svelte/icons/hand';
  import MoveHorizontal from '@lucide/svelte/icons/move-horizontal';
  import ZoomOut from '@lucide/svelte/icons/zoom-out';
  import Flag from '@lucide/svelte/icons/flag';
  import Pause from '@lucide/svelte/icons/pause';
  import Plus from '@lucide/svelte/icons/plus';
  import Play from '@lucide/svelte/icons/play';
  import ZoomIn from '@lucide/svelte/icons/zoom-in';
  import Info from '@lucide/svelte/icons/info';
  import Settings from '@lucide/svelte/icons/settings';
  import X from '@lucide/svelte/icons/x';
  import { SvelteMap, SvelteSet } from 'svelte/reactivity';
  import { sharedWaits, waitScale } from './waitScale';
  import { taskTree, visibleTaskTree } from './taskTree';
  import { activity, clockLabel, histogram, overviewTone, type Burst } from './activity';
  import { Recording, formatEventJson, ms, phase, eventLocation, describeEvent, taskLabel, taskRef, type Entry } from './recording';
  import { canWatch, chooseHandle, readAppend, type FileHandle } from './source';

  import dayLogo from '../thesis-day.svg?inline';
  import nightLogo from '../thesis-night.svg?inline';
  import example from './catalog.ndjson?url&inline';
  import { clearRecentFiles, recentFile, type Recent } from './recent';

  let sources = $state.raw<Record<string, Record<number, string>>>({});
  const themes = ['day', 'system', 'night'] as const;
  let theme = $state(document.documentElement.dataset.theme ?? 'system');
  function selectTheme(value: typeof themes[number]) {
    theme = value;
    document.documentElement.dataset.theme = value;
    try { localStorage.setItem('thesis-trace-theme', value); }
    catch { /* The theme still applies to this page. */ }
  }
  let editor = $state('phpstorm');
  let recordedRoot = $state('');
  let localRoot = $state('');
  try {
    const saved = JSON.parse(localStorage.getItem('thesis-trace-editor') ?? '{}');
    if (saved.editor === 'vscode') editor = saved.editor;
    if (typeof saved.recordedRoot === 'string') recordedRoot = saved.recordedRoot;
    if (typeof saved.localRoot === 'string') localRoot = saved.localRoot;
  } catch { /* Preferences are optional for local HTML files. */ }
  $effect(() => {
    try {
      if (editor === 'phpstorm' && !recordedRoot && !localRoot) localStorage.removeItem('thesis-trace-editor');
      else localStorage.setItem('thesis-trace-editor', JSON.stringify({ editor, recordedRoot, localRoot }));
    }
    catch { /* The settings still apply to this page. */ }
  });
  function editorLink(file: string, line: number) {
    const root = recordedRoot.replace(/\/+$/, '');
    if (recordedRoot.startsWith('/') && localRoot.startsWith('/') && file.startsWith(root + '/')) {
      file = localRoot.replace(/\/+$/, '') + file.slice(root.length);
    }
    return editor === 'vscode'
      ? 'vscode://file' + file.split('/').map(encodeURIComponent).join('/') + ':' + line + ':1'
      : 'phpstorm://open?file=' + encodeURIComponent(file) + '&line=' + line;
  }
  let recent = $state.raw<Recent>();
  const pathHint = new URLSearchParams(location.hash.slice(1)).get('path') ?? new URLSearchParams(location.search).get('path');
  const embedded = document.getElementById('trace-data');
  onMount(() => {
    if (embedded) {
      const { name, contents, sources: snippets } = JSON.parse(embedded.textContent!);
      sources = snippets ?? {};
      void openFile(new File([contents], name), false);
      return;
    }
    if (['http:', 'https:'].includes(location.protocol) && location.pathname === '/') {
      watchServer();
      return;
    }
    if (pathHint) return;
    recentFile().then(async value => {
      if (!value || generation !== 0) return;
      recent = value;
      if (value.kind === 'snapshot') {
        await reopen(value);
      } else if (canWatch && await value.handle.queryPermission({ mode: 'read' }) === 'granted' && generation === 0) {
        await watchFile(value.handle);
      }
    }).catch(() => {});
  });

  async function remember(value: Recent, token: number) {
    try {
      await recentFile(value);
      if (token === generation) recent = value;
    } catch {
      if (token === generation) message = 'Opened, but the browser could not save the recent file.';
    }
  }

  async function reopen(value: Recent) {
    if (value.kind === 'snapshot') {
      await openFile(new File([value.contents], value.name), false);
      return;
    }
    try {
      if (await value.handle.requestPermission({ mode: 'read' }) !== 'granted') {
        message = 'Read access is required to resume watching this file.';
        return;
      }
      await watchFile(value.handle);
    } catch (error) {
      message = String(error);
    }
  }

  let model = new Recording();
  function markerIcon(entry: Entry) {
    switch (entry.event) {
      case 'TaskStarted': return Play;
      case 'TaskEnded': return outcomeIcons[entry.outcome];
      case 'TaskCancellationRequested': return Hand;
      case 'TaskBodyEnded': return Flag;
    }
  }
  function markers(history: Entry[]) {
    const groups: Entry[][] = [];
    for (const entry of history) {
      const previous = groups.at(-1);
      if (previous && previous[0].at === entry.at) previous.push(entry);
      else groups.push([entry]);
    }
    return groups.filter(group => group.length > 1 || group.some(markerIcon));
  }
  function snapshot() {
    return { events: model.events.slice(), tasks: Array.from(model.tasks.values(), t => ({ ...t, history: t.history.slice(), spans: t.spans.slice(), markers: markers(t.history) })) };
  }
  let data = $state.raw(snapshot());
  let events = $derived(data.events);
  let tasks = $derived(data.tasks);
  let taskById = $derived(new Map(tasks.map(task => [task.id, task] as const)));
  let tree = $derived(taskTree(tasks));
  const taskVisibility = new SvelteMap<number, boolean>();
  let hiddenTasks = $derived.by(() => {
    const hidden = new Set<number>();
    for (const task of tasks) {
      const visible = taskVisibility.get(task.id) ?? !/(?:^|[\\/])vendor[\\/]/.test(task.location?.file ?? '');
      if (!visible) hidden.add(task.id);
    }
    return hidden;
  });
  let visibleEvents = $derived(hiddenTasks.size ? events.filter(e => !hiddenTasks.has(e.id)) : events);
  let taskMenu: HTMLDialogElement;
  function toggleTask(id: number) {
    taskVisibility.set(id, hiddenTasks.has(id));
  }
  const folded = new SvelteSet<number>();
  let visibleRows = $derived(visibleTaskTree(tree, hiddenTasks, folded));
  let foldedViewportHeight = $state(0);
  function toggleBranch(id: number) {
    if (folded.has(id)) folded.delete(id);
    else {
      foldedViewportHeight = timelineScroll.getBoundingClientRect().height;
      folded.add(id);
    }
  }
  type AxisMode = 'event' | 'compressed' | 'time';
  let axisMode = $state<AxisMode>(readToggle('thesis-trace-by-event', true) ? 'event'
    : readToggle('thesis-trace-compress-waits', true) ? 'compressed' : 'time');
  let byEvent = $derived(axisMode === 'event');
  $effect(() => savePreference('thesis-trace-compress-waits', axisMode !== 'time', true));
  $effect(() => savePreference('thesis-trace-by-event', byEvent, true));
  function coordinate(entry: Entry) {
    return byEvent ? entry.index : entry.at;
  }
  function changeAxis(mode: AxisMode) {
    if (mode === axisMode) return;
    const unitsChanged = byEvent !== (mode === 'event');
    axisMode = mode;
    expandedWaits.clear();
    if (!unitsChanged) return;
    pause();
    cursor = events[position] ? coordinate(events[position]) : 0;
    setView(0, duration);
  }
  function eventRef(index: number) {
    const entry = events[Math.round(index)];
    return entry ? 'E' + entry.number : '';
  }
  let elapsed = $derived(events.at(-1)?.at ?? 0);
  let duration = $derived(Math.max(1, byEvent ? events.length - 1 : elapsed));
  let bursts = $derived(activity(visibleEvents, elapsed));
  let overviewWidth = $state(600);
  let overviewDuration = $derived(scale.display(duration));
  let overviewStart = $derived(scale.display(viewStart) / overviewDuration * 100);
  let overviewEnd = $derived(scale.display(viewEnd) / overviewDuration * 100);
  let bins = $derived(byEvent ? [] : histogram(visibleEvents, overviewDuration,
    Math.max(1, Math.floor(overviewWidth / 4)), e => scale.display(e.at)));
  let overviewMarks = $derived(byEvent ? visibleEvents.flatMap(e => {
    const tone = overviewTone(e);
    return tone ? [{ index: e.index, tone }] : [];
  }) : []);
  let brush: { id: number; x: number; at: number; edge: 'start' | 'end' | null; start: number; end: number; dragged: boolean } | null = null;
  let brushTip = $state<{ x: number; y: number } | null>(null);
  let journal: HTMLDivElement;
  let timelineScroll: HTMLDivElement;

  function rangeLabel(at: number) {
    if (byEvent) return eventRef(at);
    const digits = Math.max(3, Math.ceil(Math.log10(1e9 / width)) + 1);
    return Number((at / 1e9).toFixed(Math.min(9, digits))) + ' s';
  }

  function clearBrush() {
    brush = null;
    brushTip = null;
  }

  async function scrollJournal(index: number, alignTop = false) {
    await tick();
    const row = journal?.querySelector<HTMLElement>('[data-event-index="' + index + '"]');
    if (!(row instanceof HTMLElement)) return;
    const bounds = journal.getBoundingClientRect();
    const visibleTop = Math.max(bounds.top, 0);
    const visibleBottom = Math.min(bounds.bottom, document.documentElement.clientHeight);
    const inViewport = visibleBottom > visibleTop;
    const top = inViewport ? visibleTop : bounds.top;
    const bottom = inViewport ? visibleBottom : bounds.bottom;
    const target = row.getBoundingClientRect();
    if (alignTop || target.top < top) journal.scrollTop += target.top - top;
    else if (target.bottom > bottom) journal.scrollTop += target.bottom - bottom;
    if (inViewport && ((target.bottom > bottom && journal.scrollTop + journal.clientHeight >= journal.scrollHeight - 1)
      || (target.top < top && journal.scrollTop === 0))) {
      row.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
  }

  function scrollToInterval() {
    const first = visibleEvents.find(e => coordinate(e) >= viewStart);
    if (first && coordinate(first) <= viewEnd) void scrollJournal(first.index, true);
  }

  function overviewTime(e: MouseEvent) {
    const bounds = (e.currentTarget as HTMLElement).getBoundingClientRect();
    return Math.round(scale.real(Math.max(0, Math.min(1, (e.clientX - bounds.left) / bounds.width)) * overviewDuration));
  }
  function startBrush(e: PointerEvent) {
    if (brush || e.button !== 0) return;
    pause();
    live = false;
    const edge = e.target instanceof HTMLElement ? e.target.dataset.edge : null;
    brush = { id: e.pointerId, x: e.clientX, at: overviewTime(e), edge: edge === 'start' || edge === 'end' ? edge : null,
      start: viewStart, end: viewEnd, dragged: false };
    (e.currentTarget as HTMLElement).setPointerCapture(e.pointerId);
  }
  function updateBrush(e: PointerEvent) {
    if (!brush || brush.id !== e.pointerId) return;
    if (!brush.dragged && Math.abs(e.clientX - brush.x) < 3) return;
    brush.dragged = true;
    const bounds = (e.currentTarget as HTMLElement).getBoundingClientRect();
    brushTip = {
      x: Math.max(0, Math.min(bounds.width, e.clientX - bounds.left)),
      y: Math.max(0, Math.min(bounds.height, e.clientY - bounds.top)),
    };
    const at = overviewTime(e);
    const delta = at - brush.at;
    if (brush.edge === 'start') {
      const start = Math.max(0, Math.min(brush.start + delta, brush.end - minWidth));
      setView(start, brush.end - start);
    } else if (brush.edge === 'end') {
      setView(brush.start, Math.min(duration, brush.end + delta) - brush.start);
    } else setView(Math.min(at, brush.at), Math.abs(at - brush.at));
  }
  function finishBrush(e: PointerEvent) {
    if (!brush || brush.id !== e.pointerId) return;
    updateBrush(e);
    if (brush.dragged) {
      scrollToInterval();
    } else if (!brush.edge) {
      seek(overviewTime(e));
    }
    clearBrush();
  }
  function toggleOverviewZoom(e: MouseEvent) {
    if (width < duration) {
      setView(0, duration);
      return;
    }
    if (e.target instanceof HTMLElement && e.target.dataset.edge) return;
    const at = overviewTime(e);
    const index = byEvent ? at : bins[Math.min(bins.length - 1, Math.floor(scale.display(at) / overviewDuration * bins.length))].first;
    const burst = bursts.find(b => b.first.index <= index && index <= b.last.index);
    if (burst) focusBurst(burst);
  }
  function focusBurst(burst: Burst) {
    inspect(burst.first);
    const span = Math.max(byEvent ? 1 : 100_000, coordinate(burst.last) - coordinate(burst.first));
    setView(coordinate(burst.first) - span * 0.08, span * 1.16);
    scrollToInterval();
  }
  function eventSummary(e: Entry) {
    if (e.event === 'TaskSuspended' && e.target != null) return 'Join ' + taskLabel(e.target, taskById);
    if (e.event === 'TaskEnded') return e.error ? e.error.class + ': ' + e.error.message : '';
    if (e.event === 'TaskCreated' && e.parent !== null) return taskRef(e.parent, taskById) + ' created ' + taskRef(e.id, taskById);
    return describe(e);
  }
  let selected = $state(0);
  let position = $state(-1);
  let cursor = $state(0);
  let fileName = $state('');
  let journalPath = $derived.by(() => {
    if (!fileName) return;
    if (embedded && location.protocol === 'file:') {
      const sibling = new URL(encodeURIComponent(fileName), location.href);
      return decodeURIComponent(sibling.pathname);
    }
    if (pathHint?.startsWith('/') && pathHint.split('/').at(-1) === fileName) return pathHint;
  });
  let sourceLabel = $state('Local recording');
  let start = $state('');
  const localDate = new Intl.DateTimeFormat(undefined, {
    year: 'numeric', month: 'short', day: 'numeric',
    hour: '2-digit', minute: '2-digit', second: '2-digit', timeZoneName: 'shortOffset',
  });
  // The writer emits microseconds; the browser Date format uses milliseconds.
  let startTime = $derived(Date.parse(start.replace(/(\.\d{3})\d+/, '$1')));
  let message = $state('');
  let watching = $state(false);
  let live = $state(false);
  let generation = 0;
  let timer: ReturnType<typeof setTimeout>;
  let input: HTMLInputElement;

  let stream: EventSource | undefined;
  function stopWatch() {
    stream?.close();
    stream = undefined;
    clearTimeout(timer);
    generation++;
    watching = false;
    live = false;
  }
  function publish(next: Recording, reset: boolean) {
    const full = width >= duration;
    model = next;
    start = next.start;
    data = snapshot();
    if (reset) {
      taskVisibility.clear();
      folded.clear();
      expandedWaits.clear();
      pause();
      drag = null;
      selected = events[0]?.id ?? 0;
      cursor = 0;
      position = events.length ? 0 : -1;
      setView(0, duration);
    } else if (full) setView(0, duration);
    if (!selected && events.length) selected = events[0].id;
    if (live && events.length) move(coordinate(events.at(-1)!));
  }
  function describe(entry: Entry) { return describeEvent(entry, taskById); }

  async function openFile(file: File, save = true) {
    stopWatch();
    const token = generation;
    try {
      const next = new Recording();
      const contents = await file.text();
      next.append(contents);
      if (!next.start) throw Error('Empty recording');
      if (token !== generation) return;
      publish(next, true);
      fileName = file.name;
      sourceLabel = 'Local recording';
      message = '';
      if (save) await remember({ kind: 'snapshot', name: file.name, contents: new Blob([contents]) }, token);
    } catch (error) {
      if (token === generation) message = String(error);
    }
  }
  function watchServer() {
    stopWatch();
    const source = new EventSource('/events');
    stream = source;
    watching = live = true;
    fileName = 'Trace';
    sourceLabel = 'Connecting';
    source.addEventListener('recording', event => {
      fileName = JSON.parse(event.data);
      publish(new Recording(), true);
      sourceLabel = 'Watching file';
      message = '';
    });
    source.onmessage = event => {
      try {
        model.append(JSON.parse(event.data));
        publish(model, false);
      } catch (error) {
        stopWatch();
        sourceLabel = 'Watch stopped';
        message = String(error);
      }
    };
    source.onerror = () => { sourceLabel = 'Reconnecting'; };
  }

  async function watchFile(previous?: FileHandle) {
    if (!canWatch) return;
    let handle: FileHandle;
    try {
      handle = previous ?? await chooseHandle();
    } catch (error) {
      if (!(error instanceof DOMException && error.name === 'AbortError')) message = String(error);
      return;
    }
    stopWatch();
    const token = generation;
    let offset = 0;
    let size = -1;
    let modified = -1;
    let next = new Recording();
    watching = live = true;
    fileName = handle.name;
    sourceLabel = 'Watching file';
    message = '';
    publish(next, true);
    let firstRead = true;
    async function poll() {
      try {
        const file = await handle.getFile();
        if (token !== generation) return;
        const reset = file.size < size || (file.size === size && modified !== file.lastModified);
        if (reset || file.size !== size) {
          const chunk = await readAppend(file, reset ? 0 : offset);
          if (token !== generation) return;
          if (reset) next = new Recording();
          next.append(chunk.text);
          if (reset || chunk.text) publish(next, reset);
          offset = chunk.offset;
          size = file.size;
          modified = file.lastModified;
        }
        if (firstRead) {
          firstRead = false;
          if (!previous) await remember({ kind: 'watch', name: handle.name, handle }, token);
        }
        if (token === generation) timer = setTimeout(poll, 500);
      } catch (error) {
        if (token !== generation) return;
        stopWatch();
        sourceLabel = 'Watch stopped';
        message = String(error);
      }
    }
    await poll();
  }
  let playing = $state(false);
  let speedSelect: HTMLSelectElement;
  const playbackRates = [0.001, 0.005, 0.01, 0.05, 0.1, 0.5, 1];
  let speed = $state(0.1);
  try {
    const saved = Number(localStorage.getItem('thesis-trace-speed'));
    if (playbackRates.includes(saved)) speed = saved;
  } catch { /* Local snapshots can run without storage. */ }
  $effect(() => savePreference('thesis-trace-speed', speed, 0.1));
  let frame = 0;
  let viewStart = $state(0);
  let width = $state(1);
  let viewEnd = $derived(viewStart + width);
  let minWidth = $derived(Math.min(byEvent ? 1 : 1_000, duration));
  let drag = $state<{ id: number; start: number; end: number } | null>(null);

  function readToggle(key: string, fallback: boolean) {
    try {
      const value = localStorage.getItem(key);
      return value === null ? fallback : value === 'true';
    } catch { return fallback; }
  }
  function savePreference(key: string, value: boolean | number, fallback: boolean | number) {
    try {
      if (value === fallback) localStorage.removeItem(key);
      else localStorage.setItem(key, String(value));
    }
    catch { /* Settings still apply when storage is unavailable. */ }
  }
  const expandedWaits = new SvelteSet<string>();
  let foldedWaits = $derived(axisMode === 'compressed'
    ? sharedWaits(visibleEvents, duration).filter(gap => !expandedWaits.has(gap.start + ':' + gap.end))
    : []);
  let visibleFolds = $derived(foldedWaits.filter(gap => gap.end > viewStart && gap.start < viewEnd));
  let scale = $derived(waitScale(foldedWaits));
  let left = $derived(scale.display(viewStart));
  let extent = $derived(scale.display(viewEnd) - left);

  let rulerWidth = $state(0);
  let eventTicks = $derived.by(() => {
    if (!byEvent || !events.length || !rulerWidth) return [];
    const labelWidth = 24 + 7 * String(events.at(-1)!.number).length;
    const minimumStep = Math.max(1, width * labelWidth / rulerWidth);
    const magnitude = 10 ** Math.floor(Math.log10(minimumStep));
    const factor = [1, 2, 5, 10].find(value => value * magnitude >= minimumStep)!;
    const step = 2 * factor * magnitude;
    const ticks: number[] = [];
    for (let i = Math.ceil(viewStart / step) * step; i <= viewEnd && i < events.length; i += step) {
      ticks.push(i);
    }
    return ticks;
  });

  function percent(time: number) {
    return (scale.display(time) - left) / extent * 100;
  }
  function timeAt(fraction: number) {
    return scale.real(left + extent * fraction);
  }
  function setView(start: number, size: number) {
    width = Math.min(duration, Math.max(minWidth, size));
    viewStart = Math.max(0, Math.min(duration - width, start));
  }
  function zoom(factor: number) {
    const anchor = cursor >= viewStart && cursor <= viewEnd ? cursor : viewStart + width / 2;
    const size = Math.min(duration, Math.max(minWidth, width * factor));
    setView(anchor - size / 2, size);
  }
  function pan(fraction: number) {
    live = false;
    pause();
    panTo(left + fraction * extent);
  }
  function panTo(start: number) {
    const maximum = Math.max(0, scale.display(duration) - extent);
    const next = Math.max(0, Math.min(maximum, start));
    const real = scale.real(next);
    setView(real, scale.real(next + extent) - real);
  }

  let scrollbar = $state<HTMLDivElement>();
  let scrollbarWidth = $state(0);
  let scrollable = $derived(Math.max(0, scale.display(duration) - extent));
  let contentWidth = $derived(Math.min(1_000_000, scrollbarWidth * scale.display(duration) / extent));
  $effect(() => {
    if (!scrollbar || !scrollable) return;
    const target = left / scrollable * (scrollbar.scrollWidth - scrollbar.clientWidth);
    if (Math.abs(scrollbar.scrollLeft - target) > 0.5) scrollbar.scrollLeft = target;
  });
  function scrollTimeline(event: Event) {
    const bar = event.currentTarget as HTMLElement;
    const travel = bar.scrollWidth - bar.clientWidth;
    if (!travel || !scrollable || Math.abs(bar.scrollLeft - left / scrollable * travel) <= 0.5) return;
    live = false;
    pause();
    panTo(bar.scrollLeft / travel * scrollable);
  }

  type Split = 'height' | 'width' | 'taskTree';
  let treeShare = $state<number>();
  const defaultTimelineShare = 65;
  let timelineShare = $state<number>();
  let timelinePercent = $derived(timelineShare ?? defaultTimelineShare);
  let eventShare = $state(60);
  let resizing: { id: number; offset: number } | null = null;

  function splitGeometry(handle: HTMLElement, split: Split) {
    const bounds = handle.parentElement!.getBoundingClientRect();
    const edge = handle.getBoundingClientRect();
    if (split === 'taskTree') {
      const ruler = handle.parentElement!.querySelector<HTMLElement>('.ruler')!.getBoundingClientRect();
      return { start: bounds.left, size: ruler.right - bounds.left, position: edge.left + edge.width / 2 };
    }
    return split === 'height'
      ? { start: bounds.top, size: bounds.height - edge.height, position: edge.top }
      : { start: bounds.left, size: bounds.width - edge.width, position: edge.left };
  }
  function setShare(split: Split, value: number) {
    if (split === 'height') timelineShare = Math.max(0, Math.min(100, value));
    else if (split === 'taskTree') treeShare = Math.max(0, Math.min(100, value));
    else eventShare = Math.max(35, Math.min(75, value));
  }
  function startResize(e: PointerEvent, split: Split) {
    if (resizing || e.button !== 0) return;
    const handle = e.currentTarget as HTMLElement;
    const { position } = splitGeometry(handle, split);
    resizing = { id: e.pointerId, offset: (split === 'height' ? e.clientY : e.clientX) - position };
    handle.setPointerCapture(e.pointerId);
  }
  function resizePane(e: PointerEvent, split: Split) {
    if (resizing?.id !== e.pointerId) return;
    const { start, size } = splitGeometry(e.currentTarget as HTMLElement, split);
    const coordinate = split === 'height' ? e.clientY : e.clientX;
    setShare(split, (coordinate - resizing.offset - start) / size * 100);
  }
  function resizeByKey(e: KeyboardEvent, split: Split) {
    const keys = split === 'height' ? ['ArrowUp', 'ArrowDown'] : ['ArrowLeft', 'ArrowRight'];
    if (!keys.includes(e.key)) return;
    e.preventDefault();
    e.stopPropagation();
    const { start, size, position } = splitGeometry(e.currentTarget as HTMLElement, split);
    setShare(split, (position - start) / size * 100 + (e.key === keys[0] ? -5 : 5));
  }

  function trackpad(viewport: HTMLElement) {
    const ruler = viewport.querySelector<HTMLElement>('.ruler')!;
    let pinch: { extent: number; anchor: number; fraction: number } | null = null;

    let scrub: { id: number; x: number; moved: boolean } | null = null;
    let skipClick = false;

    function nearCursor(event: PointerEvent) {
      const line = viewport.querySelector('.needle');
      return line && Math.abs(event.clientX - line.getBoundingClientRect().left) <= 5;
    }
    function grabCursor(event: PointerEvent) {
      skipClick = false;
      if (scrub || drag || resizing || event.button !== 0 || !nearCursor(event)) return;
      if (!(event.target instanceof Element)) return;
      event.target.setPointerCapture(event.pointerId);
      scrub = { id: event.pointerId, x: event.clientX, moved: false };
      pause();
      live = false;
      event.stopPropagation();
    }
    function dragCursor(event: PointerEvent) {
      viewport.classList.toggle('over-cursor', Boolean(scrub || nearCursor(event)));
      if (scrub?.id !== event.pointerId) return;
      if (Math.abs(event.clientX - scrub.x) >= 2) scrub.moved = true;
      if (scrub.moved) move(Math.round(timeAt(fractionAt(event.clientX))));
    }
    function releaseCursor(event: PointerEvent) {
      if (scrub?.id !== event.pointerId) return;
      skipClick = event.type === 'pointerup' && scrub.moved;
      if (skipClick) move(Math.round(timeAt(fractionAt(event.clientX))));
      scrub = null;
      viewport.classList.remove('over-cursor');
    }

    function fractionAt(x: number) {
      const bounds = ruler.getBoundingClientRect();
      return Math.max(0, Math.min(1, (x - bounds.left) / bounds.width));
    }
    function scaleAt(anchor: number, fraction: number, size: number) {
      const displayWidth = Math.min(scale.display(duration), size);
      const start = Math.max(0, Math.min(scale.display(duration) - displayWidth, scale.display(anchor) - fraction * displayWidth));
      const realStart = scale.real(start);
      setView(realStart, scale.real(start + displayWidth) - realStart);
    }
    function wheel(event: WheelEvent) {
      if (drag || scrub || resizing) return;
      const pixels = ruler.getBoundingClientRect().width;
      const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? pixels : 1;
      if (event.ctrlKey || event.metaKey) {
        event.preventDefault();
        if (pinch) return;
        pause();
        const fraction = fractionAt(event.clientX);
        scaleAt(timeAt(fraction), fraction, extent * Math.exp(event.deltaY * unit / 100));
      } else if (width < duration) {
        const horizontal = Math.abs(event.deltaX) > Math.abs(event.deltaY);
        if (!horizontal && !event.shiftKey) return;
        const delta = horizontal ? event.deltaX : event.deltaY;
        if (!delta) return;
        event.preventDefault();
        pan(delta * unit / pixels);
      }
    }
    // Safari sends cumulative gesture scales from the start of a pinch.
    type Gesture = MouseEvent & { scale: number };
    function gestureStart(event: Event) {
      if (drag || scrub || resizing) return;
      event.preventDefault();
      pause();
      const fraction = fractionAt((event as Gesture).clientX);
      pinch = { extent, fraction, anchor: timeAt(fraction) };
    }
    function gestureChange(event: Event) {
      if (!pinch) return;
      event.preventDefault();
      const scale = (event as Gesture).scale;
      if (scale > 0) scaleAt(pinch.anchor, pinch.fraction, pinch.extent / scale);
    }
    function gestureEnd(event: Event) {
      if (pinch) event.preventDefault();
      pinch = null;
    }
    const listeners = new AbortController();
    const options = { passive: false, signal: listeners.signal };
    const capture = { capture: true, signal: listeners.signal };
    viewport.addEventListener('pointerdown', grabCursor, capture);
    viewport.addEventListener('pointermove', dragCursor, capture);
    viewport.addEventListener('pointerup', releaseCursor, capture);
    viewport.addEventListener('lostpointercapture', releaseCursor, capture);
    viewport.addEventListener('click', event => {
      if (!skipClick || !event.detail) return;
      skipClick = false;
      event.stopPropagation();
      event.preventDefault();
    }, capture);
    viewport.addEventListener('wheel', wheel, options);
    viewport.addEventListener('gesturestart', gestureStart, options);
    viewport.addEventListener('gesturechange', gestureChange, options);
    viewport.addEventListener('gestureend', gestureEnd, options);
    return { destroy: () => listeners.abort() };
  }
  function reveal(time: number) {
    if (time < viewStart || time > viewEnd) setView(time - width / 2, width);
  }
  function pointerTime(event: PointerEvent) {
    const bounds = (event.currentTarget as HTMLElement).getBoundingClientRect();
    const fraction = Math.max(0, Math.min(1, (event.clientX - bounds.left) / bounds.width));
    return Math.round(timeAt(fraction));
  }
  function beginRange(event: PointerEvent) {
    if (drag || event.button !== 0 || (event.target instanceof Element && event.target.closest('button'))) return;
    pause();
    live = false;
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
    const time = pointerTime(event);
    drag = { id: event.pointerId, start: time, end: time };
  }
  function moveOnRuler(event: PointerEvent) {
    if (drag?.id !== event.pointerId) return;
    drag.end = pointerTime(event);
  }
  function endRange(event: PointerEvent) {
    if (drag?.id !== event.pointerId) return;
    const end = pointerTime(event);
    const size = Math.abs(end - drag.start);
    const pixels = Math.abs(percent(end) - percent(drag.start)) / 100 * (event.currentTarget as HTMLElement).clientWidth;
    if (pixels >= 4) {
      const start = Math.min(drag.start, end);
      setView(start, size);
      scrollToInterval();
    } else {
      seek(end);
    }
    drag = null;
  }
  let task = $derived(tasks.find(t => t.id === selected && !hiddenTasks.has(t.id)) ?? tasks.find(t => !hiddenTasks.has(t.id)));
  let current = $derived(task?.history.findLast(e => e.index <= position));
  let sourceLocation = $derived(current && eventLocation(current, model.tasks));
  let run = $derived.by(() => {
    if (!task || !current || current.event !== 'TaskResumed') return null;
    const start = current;
    const previous = task.history.findLast(e => e.index < start.index && e.event === 'TaskSuspended');
    const from = previous?.event === 'TaskSuspended' ? previous.caller : null;
    const end = task.history.find(e => e.index > start.index && e.event !== 'TaskCancellationRequested');
    const to = end?.event === 'TaskBodyEnded' || end?.event === 'TaskEnded' ? end.error : null;
    return {
      from, to, end,
      sameLine: from && to && from.file === to.file && from.line === to.line,
      endLabel: end?.event === 'TaskSuspended' ? null : end ? phase(end) : 'End of run not recorded',
    };
  });

  const outcomeIcons = { Failed: ExclamationMark, Cancelled: X, Returned: Check };

  function eventLabel(entry: Entry) {
    return entry.event === 'TaskCancellationRequested' ? 'CancelRequested' : entry.event;
  }

  function eventTone(entry?: Entry) {
    if (entry?.event === 'TaskCancellationRequested') return 'cancelled';
    if (entry?.event === 'TaskEnded') return entry.outcome.toLowerCase();
    if (entry?.event === 'TaskBodyEnded') {
      const last = taskById.get(entry.id)?.history.at(-1);
      return last?.event === 'TaskEnded' ? last.outcome.toLowerCase() : 'pending';
    }
  }

  function pause() {
    cancelAnimationFrame(frame);
    playing = false;
  }
  function move(value: number) {
    reveal(value);
    cursor = value;
    const index = byEvent ? Math.min(events.length - 1, Math.floor(value)) : events.findLastIndex(e => e.at <= value);
    if (index !== position) void scrollJournal(index);
    position = index;
  }
  function seek(value: number) {
    live = false;
    pause();
    move(value);
  }
  function inspect(entry: Entry) {
    live = false;
    pause();
    position = entry.index;
    selected = entry.id;
    cursor = coordinate(entry);
    reveal(cursor);
    void scrollJournal(entry.index);
  }
  async function inspectJournalEvent(entry: Entry) {
    inspect(entry);
    if (!visibleRows.some(row => row.task.id === entry.id)) {
      const index = tree.findIndex(row => row.task.id === entry.id);
      let depth = tree[index].depth;
      for (let i = index - 1; i >= 0 && depth > 0; --i) {
        if (tree[i].depth >= depth) continue;
        depth = tree[i].depth;
        if (!hiddenTasks.has(tree[i].task.id)) folded.delete(tree[i].task.id);
      }
    }
    await tick();
    const row = timelineScroll.querySelector<HTMLElement>('[data-task-id="' + entry.id + '"]');
    if (!row) return;
    if (timelineShare !== undefined && timelineScroll.clientHeight < row.offsetHeight + 32) {
      timelineShare = undefined;
      await tick();
    }
    row.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  }
  function step(direction: number) {
    const next = direction > 0 ? visibleEvents.find(e => e.index > position) : visibleEvents.findLast(e => e.index < position);
    if (next) inspect(next);
  }
  function play() {
    live = false;
    if (playing) return pause();
    if (cursor >= duration) move(0);
    playing = true;
    let last = performance.now();
    function tick(now: number) {
      move(Math.min(duration, cursor + (now - last) * speed * (byEvent ? 0.01 : 1_000_000)));
      last = now;
      if (cursor === duration) pause();
      else frame = requestAnimationFrame(tick);
    }
    frame = requestAnimationFrame(tick);
  }

  let settings: HTMLDialogElement;
  let help = $state<HTMLDialogElement>(null!);

  let resetting = $state(false);
  let resetStatus = $state('');
  async function resetSettings() {
    resetting = true;
    resetStatus = '';
    theme = 'system';
    delete document.documentElement.dataset.theme;
    editor = 'phpstorm';
    recordedRoot = localRoot = '';
    speed = 0.1;
    changeAxis('event');
    expandedWaits.clear();
    recent = undefined;
    try {
      await Promise.all([
        clearRecentFiles(),
        Promise.resolve().then(() => {
          for (const key of Object.keys(localStorage)) {
            if (key.startsWith('thesis-trace-')) localStorage.removeItem(key);
          }
        }),
      ]);
      resetStatus = 'Settings cleared.';
    } catch {
      resetStatus = 'Defaults restored. Some browser storage could not be cleared.';
    } finally {
      resetting = false;
    }
  }

  function handleShortcut(event: KeyboardEvent) {
    if (taskMenu?.open || settings?.open || help?.open || !visibleEvents.length || event.defaultPrevented || event.isComposing || event.altKey || event.ctrlKey || event.metaKey) return;
    const target = event.target;
    if (target instanceof HTMLSelectElement && (target !== speedSelect || event.key !== ' ' || target.matches(':open'))) return;
    if (target instanceof HTMLElement && (target.isContentEditable || target.closest('textarea, input:not([type="range"])'))) return;

    if (event.shiftKey && event.key !== 'ArrowLeft' && event.key !== 'ArrowRight' && event.key !== '+') return;

    switch (event.key) {
      case ' ':
        if (!event.repeat) play();
        break;
      case 'ArrowLeft':
      case 'ArrowRight': {
        const direction = event.key === 'ArrowLeft' ? -1 : 1;
        if (event.shiftKey) inspect(direction < 0 ? visibleEvents[0] : visibleEvents[visibleEvents.length - 1]);
        else step(direction);
        break;
      }
      case '+': case '=': zoom(0.5); break;
      case '-': zoom(2); break;
      case '[': pan(-0.25); break;
      case ']': pan(0.25); break;
      case '0': setView(0, duration); break;
      case 'Home': inspect(visibleEvents[0]); break;
      case 'End': inspect(visibleEvents[visibleEvents.length - 1]); break;
      default: return;
    }
    event.preventDefault();
  }

  onDestroy(() => { pause(); stopWatch(); });
</script>

{#snippet splitter(split: Split)}
  <div class="splitter {split}" role="separator" tabindex="0"
    data-tip={split === 'taskTree' ? 'Drag to resize the task tree' : undefined}
    aria-label={split === 'height' ? 'Timeline height' : split === 'taskTree' ? 'Task tree width' : 'Events width'}
    aria-orientation={split === 'height' ? 'horizontal' : 'vertical'}
    aria-valuenow={Math.round(split === 'height' ? timelinePercent : split === 'taskTree' ? treeShare ?? 20 : eventShare)}
    aria-valuemin={split === 'width' ? 35 : 0} aria-valuemax={split === 'width' ? 75 : 100}
    onpointerdown={e => startResize(e, split)} onpointermove={e => resizePane(e, split)}
    onlostpointercapture={() => resizing = null} onkeydown={e => resizeByKey(e, split)}
    ondblclick={() => { if (split === 'height') timelineShare = undefined; else if (split === 'taskTree') treeShare = undefined; else eventShare = 60; }}>
  </div>
{/snippet}

{#snippet locationLabel(location: { file: string; line: number })}
  {location.file.split('/').at(-1)}:{location.line}
{/snippet}

{#snippet sourceLink(location: { file: string; line: number }, name?: string | null)}
  <a class="source-link" href={editorLink(location.file, location.line)} data-tip={location.file + ':' + location.line}>{#if name}{name}{:else}{@render locationLabel(location)}{/if}</a>
{/snippet}

{#snippet eventDetail(entry: Entry, text: string)}
  {@const location = eventLocation(entry, model.tasks)}
  {text}{#if location}{text ? ' · ' : ''}{@render sourceLink(location)}{/if}
{/snippet}

{#snippet sourceExcerpt(location: { file: string; line: number })}
  {#if typeof sources[location.file]?.[location.line] === 'string'}
    <div class="source-lines" aria-label="Source at export time">
      {#each [-2, -1, 0, 1, 2] as offset}
        {@const number = location.line + offset}
        {@const text = sources[location.file][number]}
        {#if text !== undefined}<div class:current-line={offset === 0}><span>{number}</span><code>{text}</code></div>{/if}
      {/each}
    </div>
  {/if}
{/snippet}

{#snippet sourceBlock(location: { file: string; line: number }, label?: string)}
  <div class="source-block">
    <p class="source-caption">{#if label}{label} · {/if}{@render sourceLink(location)}</p>
    {@render sourceExcerpt(location)}
  </div>
{/snippet}

{#snippet closeDialog()}
  <form method="dialog">
    <button class="settings-button dialog-close" aria-label="Close" data-tip="Close"><X size={16} aria-hidden="true" /></button>
  </form>
{/snippet}

<svelte:window onkeydown={handleShortcut} />
<div id="studio-tooltip" class="studio-tooltip" role="tooltip" popover="manual" use:tooltip></div>

<section class="workspace">
  {#if pathHint && !fileName}<p>Select this recording in the file picker: <code>{pathHint}</code></p>{/if}
  <div class="sources">
    <a class="brand" href="https://github.com/thesis-php/thesis" target="_blank" rel="noreferrer">
      <picture>
        <source media={theme === 'system' ? '(prefers-color-scheme: dark)' : theme === 'night' ? 'all' : 'not all'} srcset={nightLogo}>
        <img src={dayLogo} alt="Thesis on GitHub">
      </picture>
    </a>
    {#if !embedded}
      <input hidden type="file" bind:this={input} onchange={() => { const file = input.files?.[0]; input.value = ''; if (file) openFile(file); }} />
      <button onclick={() => input.click()}>Open file…</button>
    {/if}
    {#if !fileName && recent}
      <button onclick={() => recent && reopen(recent)}>{recent.kind === 'watch' ? 'Resume watching' : 'Reopen'} {recent.name}</button>
    {/if}
    {#if watching}
      <button onclick={() => { stopWatch(); sourceLabel = 'Watch stopped'; }}>Stop watching</button>
      <label><span class="check-control"><input type="checkbox" bind:checked={live} onchange={() => { pause(); if (live && events.length) move(coordinate(events.at(-1)!)); }} /><Check size={13} aria-hidden="true" /></span> Follow latest</label>
    {:else if !embedded}
      <button disabled={!canWatch} onclick={() => watchFile()}>Watch file…</button>
      {#if !canWatch}<span>Open in Chrome or Edge to watch a local file.</span>{/if}
    {/if}
    {#if embedded && fileName}
      <div class="snapshot-details">
        {#if Number.isFinite(startTime)}<time datetime={start} data-tip={start}>{localDate.format(startTime)}</time>{/if}
        <span data-tip={ms(events.at(-1)?.at ?? 0) + ' ms'}>{clockLabel(events.at(-1)?.at ?? 0)}</span>
      </div>
    {:else if fileName}
      <span class="offline"><Circle size={8} aria-hidden="true" /> {sourceLabel}</span>
    {/if}
    <div class="page-actions">
      {#if fileName && events.length}
        <div class="axis-mode segmented" role="group" aria-label="Timeline scale">
          <button aria-label="By event" data-tip="By event" aria-pressed={byEvent} onclick={() => changeAxis('event')}><Columns4 size={14} aria-hidden="true" /></button>
          <button aria-label="By time with compressed waits" data-tip="By time with compressed waits" aria-pressed={axisMode === 'compressed'} onclick={() => changeAxis('compressed')}><ClockFading size={14} aria-hidden="true" /></button>
          <button aria-label="By time" data-tip="By time" aria-pressed={axisMode === 'time'} onclick={() => changeAxis('time')}><Clock size={14} aria-hidden="true" /></button>
        </div>
        <button class="settings-button" aria-haspopup="dialog" aria-label="Trace help" data-tip="Trace help" onclick={() => help.showModal()}>
          <Info size={16} aria-hidden="true" />
        </button>
      {/if}
      <button class="settings-button" aria-haspopup="dialog" data-tip="Settings" aria-label="Settings" onclick={() => settings.showModal()}>
        <Settings size={16} aria-hidden="true" />
      </button>
    </div>
  </div>
  {#if message}<p role="alert">{message}</p>{/if}
  {#if fileName}
  {#if !embedded}
  <div class="intro"><div><h1>{fileName}</h1>{#if Number.isFinite(startTime)}<p>Recording started · <time datetime={start} data-tip={start}>{localDate.format(startTime)}</time></p>{/if}</div><div class="stats"><div><b>{ms(events.at(-1)?.at ?? 0)} <small>ms</small></b><span>Duration</span></div></div></div>
  {/if}
  {#if !events.length}<p>{watching ? 'Waiting for complete events…' : 'This recording contains no events.'}</p>{:else}
  <div class="recording-panes" class:resized={timelineShare !== undefined} style:--timeline-height={`calc(${timelinePercent}% - ${8 * timelinePercent / 100}px)`}>
  <section class="panel timeline" class:collapsed={timelineShare === 0}>
    <dialog closedby="any" class="settings task-menu" bind:this={taskMenu} aria-labelledby="task-filter-title">
      <div class="panelhead"><h2 id="task-filter-title">Visible tasks</h2>
        {@render closeDialog()}
      </div>
      <div class="task-menu-actions">
        <button class="settings-button" disabled={!hiddenTasks.size} onclick={() => { for (const task of tasks) taskVisibility.set(task.id, true); }}>Show all tasks</button>
        <button class="settings-button" disabled={hiddenTasks.size === tasks.length}
          onclick={() => { for (const task of tasks) taskVisibility.set(task.id, false); }}>Hide all tasks</button>
      </div>
      <div class="settings-body">
        {#each tree as { task: item, depth } (item.id)}
          {@const label = taskLabel(item.id, taskById)}
          {@const location = label === taskRef(item.id, taskById) ? item.location : null}
          <div class="task-option" style:padding-left={Math.min(depth * 12, 60) + 'px'}>
            <label>
              <span class="check-control"><input type="checkbox" checked={!hiddenTasks.has(item.id)} onchange={() => toggleTask(item.id)} /><Check size={13} aria-hidden="true" /></span>
              <span class="tree-label">{label}{location ? ' ·' : ''}</span>
            </label>
            {#if location}{@render sourceLink(location)}{/if}
          </div>
        {/each}
      </div>
    </dialog>
    <dialog closedby="any" class="settings" bind:this={help} aria-labelledby="help-title">
      <div class="panelhead"><h2 id="help-title">Trace help</h2>
        {@render closeDialog()}
      </div>
      <div class="settings-body">
        <h3>Timeline legend</h3>
        <div class="legend">
          <span>{'E{N}'} · Event</span>
          <span>{'T{N}'} · Task</span>
          <span>{'D{N}'} · Daemon</span>
        </div>
        <div class="legend">
          <span><span class="marker created" aria-hidden="true"><Plus /></span>Created</span>
          <span><span class="marker" aria-hidden="true"><Play /></span>Started</span>
          <span><i class="slice" aria-hidden="true"></i>Running</span>
          <span><i class="slice wait" aria-hidden="true"></i>Suspended</span>
          <span>
            {#each ['pending', 'returned', 'cancelled', 'failed'] as tone}
              <span class="marker" data-tone={tone} aria-hidden="true"><Flag /></span>
            {/each}
            Body ended
          </span>
          <span><span class="marker" data-tone="cancelled" aria-hidden="true"><Hand /></span>Cancel request</span>
          {#each Object.entries(outcomeIcons) as [outcome, Icon]}
            <span><span class="marker" data-tone={outcome.toLowerCase()} aria-hidden="true"><Icon /></span>{outcome}</span>
          {/each}
        </div>
        <h3>Keyboard and mouse shortcuts</h3>
        <div class="shortcuts">
          <span><kbd>+</kbd> <kbd>−</kbd> or <kbd>⌘</kbd>/<kbd>Ctrl</kbd> + wheel to zoom</span>
          <span><kbd>[</kbd> <kbd>]</kbd> or <kbd>Shift</kbd> + wheel to pan</span>
          <span><kbd>0</kbd> Fit recording</span>
          <span><kbd>Space</kbd> Play / pause</span>
          <span><kbd>←</kbd> <kbd>→</kbd> Step by event</span>
          <span><kbd>Shift</kbd> + <kbd>←</kbd> / <kbd>→</kbd> or <kbd>Home</kbd> / <kbd>End</kbd> First / last event</span>
          <span>Click the overview to seek, drag to select a range, or drag either edge to resize it.</span>
          <span>The event overview marks errors and cancellations. Time scales show event density. Double-click a group of events to zoom in. When zoomed in, double-click anywhere on the overview to fit the recording.</span>
        </div>
      </div>
    </dialog>
    <div class="scroll" use:trackpad bind:this={timelineScroll} style:height={folded.size ? foldedViewportHeight + 'px' : undefined}><div class="chart" class:event-axis={byEvent} style:--tree-width={treeShare === undefined ? undefined : `calc(${treeShare}% - ${24 * treeShare / 100}px)`}>
    <div class="row axis">
      <div class="timeline-heading">
        <h2>Timeline</h2>
        <button aria-haspopup="dialog" data-tip="Choose visible tasks" onclick={() => taskMenu.showModal()}>
          {hiddenTasks.size ? (tasks.length - hiddenTasks.size) + ' of ' : ''}{tasks.length} {tasks.length === 1 ? 'task' : 'tasks'}
        </button>
      </div>
      <div class="ruler" bind:clientWidth={rulerWidth} class:with-folds={visibleFolds.length > 0} role="group" aria-label={byEvent ? "Event ruler" : "Time ruler"} data-tip="Drag or pinch to zoom · Swipe sideways to pan"
      onpointerdown={beginRange} onpointermove={moveOnRuler}
      onpointerup={endRange} onlostpointercapture={() => drag = null}>
      {#if byEvent}
        {#each eventTicks as index (index)}
          <span style:left={percent(index)+'%'}>{eventRef(index)}</span>
        {/each}
      {:else}
      {#each [0, 25, 50, 75, 100] as tick}
        {@const at = Math.round(timeAt(tick / 100))}
        {@const unit = width >= 1e9 ? 1e9 : 1e6}
        {@const digits = Math.max(0, Math.ceil(-Math.log10(width / 4 / unit)) + 1)}
        <span style:left={tick+'%'} data-tip={ms(at) + ' ms'}>{Number((at / unit).toFixed(digits))} {unit === 1e9 ? 's' : 'ms'}</span>
      {/each}
      {/if}
      {#each visibleFolds as gap}
        {@const start = percent(Math.max(viewStart, gap.start))}
        {@const end = percent(Math.min(viewEnd, gap.end))}
        <button class="folded-wait" style:left={start+'%'} style:right={(100-end)+'%'}
          data-tip={'Expand ' + clockLabel(gap.end-gap.start) + ' of waiting'}
          aria-label={'Expand wait of ' + clockLabel(gap.end-gap.start)} onclick={() => expandedWaits.add(gap.start + ':' + gap.end)}>
          {Math.round(ms(gap.end-gap.start))} ms
        </button>
      {/each}
      {#if drag}<i class="range-preview" style:left={percent(Math.min(drag.start, drag.end))+'%'} style:right={(100-percent(Math.max(drag.start, drag.end)))+'%'}></i>{/if}
    </div></div>
    {#each visibleRows as { task: item, depth, last, hasChildren, guides } (item.id)}
      {@const label = taskLabel(item.id, taskById)}
      {@const ref = taskRef(item.id, taskById)}
      <div class="row" data-task-id={item.id} class:selected={task?.id === item.id}>
        <div class="task-label" style:--depth={depth}>
          <div class="tree-lines" aria-hidden="true">
            {#each guides as level}
              <i class="tree-guide" style:--level={level}></i>
            {/each}
            {#if depth > 0}
              <i class="tree-guide" class:last style:--level={depth - 1}></i>
              <i class="tree-arm" style:--level={depth - 1}></i>
            {/if}
            {#if hasChildren && !folded.has(item.id)}
              <i class="tree-guide outgoing" style:--level={depth}></i>
            {/if}
          </div>
          {#if hasChildren}
            <button class="branch" aria-expanded={!folded.has(item.id)} aria-label={(folded.has(item.id) ? 'Expand ' : 'Collapse ') + taskLabel(item.id, taskById)}
              onclick={() => toggleBranch(item.id)}>{#if folded.has(item.id)}<ChevronRight size={14} aria-hidden="true" />{:else}<ChevronDown size={14} aria-hidden="true" />{/if}</button>
          {:else}
            <span class="tree" aria-hidden="true">{#if depth === 0}<Diamond size={12} aria-hidden="true" />{/if}</span>
          {/if}
          <div class="task-name">
            <button class="task" aria-label={label} data-tip={label} onclick={() => inspect(item.history[0])}>{item.location ? ref + ' ·' : label}</button>
            {#if item.location}{@render sourceLink(item.location, item.name === ref ? null : item.name)}{/if}
          </div>
          <button class="hide-task" data-tip="Hide" aria-label={'Hide '+taskRef(item.id, taskById)} onclick={() => toggleTask(item.id)}>
            <X size={12} aria-hidden="true" />
          </button>
        </div>
        <div class="track">
          {#each eventTicks as index (index)}
            <i class="event-gridline" aria-hidden="true" style:left={percent(index)+'%'}></i>
          {/each}
          {#each item.spans as span}
            {@const start = coordinate(span.start)}
            {@const end = span.end ? coordinate(span.end) : duration}
            {#if span.start.event === 'TaskCreated'}
              {#if start >= viewStart && start <= viewEnd}
                {@const started = item.history.find(e => e.event === 'TaskStarted')}
                <button class="marker created" style:z-index={2 + span.start.index} style:left={percent(start)+'%'} aria-label={taskLabel(item.id, taskById)+' · Created'}
                  data-tip={started ? 'Created · Time to first run: ' + clockLabel(started.at - span.start.at) : 'Created'}
                  onclick={() => inspect(span.start)}><Plus size={12} aria-hidden="true" /></button>
              {/if}
            {:else if span.start.event !== 'TaskBodyEnded' && end > start && end > viewStart && start < viewEnd}
              <button class="slice" class:wait={span.start.event === 'TaskSuspended'}
                class:joined-end={span.start.event !== 'TaskSuspended' && span.end && markerIcon(span.end) && end <= viewEnd}
                style:--span-start={percent(Math.max(viewStart, start))+'%'} style:--span-end={percent(Math.min(viewEnd, end))+'%'}
                data-tip={'E'+span.start.number+' · '+phase(span.start)+' · '+ms((span.end?.at ?? elapsed)-span.start.at)+' ms'}
                aria-label={taskLabel(item.id, taskById)+' · E'+span.start.number+' · '+span.start.event} onclick={() => inspect(span.start)}></button>
            {/if}
          {/each}
          {#each (byEvent ? item.history.filter(markerIcon).map(e => [e]) : item.markers) as group}
            {@const e = group.at(-1)!}
            {#if coordinate(e) >= viewStart && coordinate(e) <= viewEnd}
              {@const label = group.map(entry => 'E' + entry.number + ' ' + eventLabel(entry)).join(' → ')}
              {@const Marker = markerIcon(e)}
              <button class="marker" style:z-index={2 + e.index} data-tone={eventTone(e)}
                style:left={percent(coordinate(e))+'%'} data-tip={label} aria-label={taskLabel(item.id, taskById)+' · '+label}
                onclick={() => inspect(group[(group.findIndex(entry => entry.index === position) + 1) % group.length])}>
                {#if Marker}<Marker size={12} aria-hidden="true" />{/if}{group.length > 1 ? group.length : ''}
              </button>
            {/if}
          {/each}
        </div>
      </div>
    {/each}
    {#if cursor >= viewStart && cursor <= viewEnd}
      <div class="cursor-track" aria-hidden="true"><i class="needle" style:left={percent(cursor)+'%'}></i></div>
    {/if}
    {#if width < duration}
      <div class="scrollbar-row">
        <div class="plot-scrollbar" role="region" aria-label="Scroll timeline" tabindex="0"
          bind:this={scrollbar} bind:clientWidth={scrollbarWidth} onscroll={scrollTimeline}>
          <div style:width={contentWidth+'px'}></div>
        </div>
      </div>
    {/if}
    {@render splitter('taskTree')}
    </div></div>
    <div class="controls transport">
      <div class="segmented" role="group" aria-label="Event navigation">
        <button aria-label="Previous event" data-tip="Previous event" data-shortcut="←" onclick={() => step(-1)}><ChevronLeft size={14} aria-hidden="true" /></button>
        <button aria-label="Next event" data-tip="Next event" data-shortcut="→" onclick={() => step(1)}><ChevronRight size={14} aria-hidden="true" /></button>
      </div>
      <div class="playback" role="group" aria-label="Playback">
        <output data-tip="Playback position">{byEvent ? eventRef(position) : (cursor / 1e9).toFixed(3) + ' s'}</output>
        <div class="play-split">
          <button class="play" data-tip={playing ? 'Pause' : 'Play recording'} data-shortcut="Space" aria-label={playing ? 'Pause' : 'Play recording'} onclick={play}>{#if playing}<Pause size={14} aria-hidden="true" />{:else}<Play size={14} aria-hidden="true" />{/if}</button>
          <span class="speed-picker"><select aria-label="Playback speed" data-tip={`Playback speed · ${speed}×`} bind:this={speedSelect} bind:value={speed}>
            {#each playbackRates as rate}
              <option value={rate}>{rate}×</option>
            {/each}
          </select><ChevronDown size={14} aria-hidden="true" /></span>
        </div>
      </div>
      <div class="segmented" role="group" aria-label="Timeline zoom">
        <button aria-label="Zoom out" data-tip="Zoom out" data-shortcut="−" disabled={width >= duration} onclick={() => zoom(2)}><ZoomOut size={14} aria-hidden="true" /></button>
        <button aria-label="Zoom in" data-tip="Zoom in" data-shortcut="+" disabled={width <= minWidth} onclick={() => zoom(0.5)}><ZoomIn size={14} aria-hidden="true" /></button>
        <button aria-label="Fit recording" data-tip="Fit recording" data-shortcut="0" disabled={width >= duration} onclick={() => setView(0, duration)}><MoveHorizontal size={14} aria-hidden="true" /></button>
      </div>
      <div class="overview">
        <div class="overview-track" style:--window-midpoint={(overviewStart + overviewEnd) / 2 + '%'} role="slider" tabindex="0" aria-label="Recording position" aria-valuemin={0} aria-valuemax={duration}
          aria-valuenow={Math.round(cursor)} aria-valuetext={byEvent ? eventRef(position) : clockLabel(cursor)} ondblclick={toggleOverviewZoom}
          bind:clientWidth={overviewWidth} onpointerdown={startBrush} onpointermove={updateBrush}
          onpointerup={finishBrush} onpointercancel={clearBrush} onlostpointercapture={clearBrush}>
          {#if byEvent}
            <i class="overview-baseline"></i>
            {#each overviewMarks as mark}
              <i class="overview-mark" data-tone={mark.tone} style:left={mark.index / duration * 100+'%'}></i>
            {/each}
          {:else}
            {#each bins as bin}
              <i class="activity-bin" data-tone={bin.tone || undefined} style:height={bin.height+'%'}></i>
            {/each}
          {/if}
          <i class="overview-cursor" style:left={scale.display(cursor) / overviewDuration * 100+'%'}></i>
          <i class="overview-window" style:left={overviewStart+'%'} style:right={(100-overviewEnd)+'%'}></i>
          <i class="overview-edge" data-edge="start" style:--edge={overviewStart+'%'} data-tip="Drag start of time range"></i>
          <i class="overview-edge" data-edge="end" style:--edge={overviewEnd+'%'} data-tip="Drag end of time range"></i>
          {#if brushTip}
            <span class="overview-tip" class:to-left={brushTip.x > overviewWidth / 2}
              style:left={brushTip.x+'px'} style:top={brushTip.y+'px'}>
              {rangeLabel(viewStart)} – {rangeLabel(viewEnd)}
            </span>
          {/if}
        </div>
      </div>
    </div>

  </section>
  {@render splitter('height')}
  <div class="event-workspace" style:--events-fr={eventShare + 'fr'} style:--inspector-fr={(100 - eventShare) + 'fr'} style:--event-id-width={String(events.at(-1)?.number ?? 1).length + 1 + 'ch'}>
    {#if events.length}
      <section class="panel">
        <div class="panelhead journal-heading">
          <h2>Events <span class="event-count">({visibleEvents.length})</span></h2>
          {#if journalPath}
            <a class="source-link" href={editorLink(journalPath, 1)} data-tip={`Open in ${editor === 'vscode' ? 'VS Code' : 'PhpStorm'} · ${journalPath}`}>{fileName}</a>
          {/if}
        </div>
        <div class="event-journal" bind:this={journal}>
        {#each visibleEvents as e (e.index)}
          <div class="event" data-event-index={e.index} class:active={position === e.index}>
            <code>E{e.number}</code><button class="event-time" tabindex="-1" data-tip={e.at + ' ns'} onclick={() => inspectJournalEvent(e)}><time>{clockLabel(e.at)}</time></button><code>{taskRef(e.id, taskById)}</code><button class="event-select" aria-label={'Inspect E' + e.number} onclick={() => inspectJournalEvent(e)}>{e.event === 'TaskEnded' ? e.outcome : eventLabel(e).replace(/^Task/, '')}</button><span>{@render eventDetail(e, eventSummary(e))}</span>
          </div>
        {/each}
        </div>
      </section>
    {/if}
    {#if task}{@render splitter('width')}<section class="panel inspector">
      <div class="panelhead"><h2>Source</h2><span class="inspector-task">{taskLabel(task.id, taskById)}</span></div>
      <div class="details">
        {#if current}
          {#if run}
            {#if run.from}{@render sourceBlock(run.from, 'Resumed after wait')}{:else}<p>Resumed after wait</p>{/if}
            {#if run.endLabel}
              <p>{run.endLabel}{#if run.end}<time> · {clockLabel(run.end.at)}</time>{/if}</p>
            {/if}
            {#if run.to && !run.sameLine}{@render sourceBlock(run.to)}{/if}
          {:else if sourceLocation}
            {@render sourceBlock(sourceLocation)}
          {/if}
          <details class="event-json">
            <summary><ChevronRight size={14} aria-hidden="true" /> Event JSON</summary>
            <pre>{formatEventJson(current.json)}</pre>
          </details>
        {:else if task.location}
          {@render sourceBlock(task.location)}
        {/if}
      </div>
    </section>{/if}
  </div>
  </div>
  {/if}
  {:else}<p>Select a trace file to start, or <a href={example} download="catalog.ndjson">download the example recording</a>.</p>{/if}
</section>

<dialog closedby="any" class="settings" bind:this={settings} aria-labelledby="page-settings">
  <div class="panelhead"><h2 id="page-settings">Settings</h2>
    {@render closeDialog()}
  </div>
  <div class="preferences">
    <section aria-labelledby="display-settings">
      <h3 id="display-settings">Display</h3>
      <fieldset class="theme-picker">
        <legend>Theme</legend>
        <div class="theme-options">
          {#each themes as value}
            <label><input type="radio" name="theme" checked={theme === value} onchange={() => selectTheme(value)} />
              {value[0].toUpperCase() + value.slice(1)}</label>
          {/each}
        </div>
      </fieldset>
    </section>
    <section aria-labelledby="source-settings">
      <h3 id="source-settings">Source links</h3>
      <label class="preference-row">Open in <span class="select-control"><select bind:value={editor}><option value="phpstorm">PhpStorm</option><option value="vscode">VS Code</option></select><ChevronDown size={14} aria-hidden="true" /></span></label>
      <label class="preference-row">Recorded directory <input type="text" bind:value={recordedRoot} placeholder="/app" /></label>
      <label class="preference-row">Local directory <input type="text" bind:value={localRoot} placeholder="/home/me/project" /></label>
    </section>
  </div>
  <footer class="settings-footer">
    <button class="settings-button" disabled={resetting} data-tip="Clears saved preferences from this browser." onclick={resetSettings}>Reset all settings</button>
    {#if resetStatus}<p role="status">{resetStatus}</p>{/if}
  </footer>
</dialog>
