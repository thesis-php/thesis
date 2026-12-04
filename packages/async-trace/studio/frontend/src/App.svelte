<script lang="ts">
  import { onDestroy, onMount } from 'svelte';
  import { SvelteSet } from 'svelte/reactivity';
  import { taskTree } from './taskTree';
  import { activity, clockLabel, histogram, type Burst } from './activity';
  import { Recording, ms, phase, describeEvent, type Entry } from './recording';
  import { canWatch, chooseHandle, readAppend, type FileHandle } from './source';

  import logo from '../thesis-logo.png?inline';
  import example from './catalog.ndjson?url&inline';
  import { recentFile, type Recent } from './recent';

  let recent = $state.raw<Recent>();
  const pathHint = new URLSearchParams(location.hash.slice(1)).get('path') ?? new URLSearchParams(location.search).get('path');
  onMount(() => {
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
  function markers(history: Entry[]) {
    const groups: Entry[][] = [];
    for (const entry of history) {
      const previous = groups.at(-1);
      if (previous && previous[0].at === entry.at) previous.push(entry);
      else groups.push([entry]);
    }
    return groups.filter(group => group.length > 1 || group.some(e => e.event === 'TaskEnded' || e.event === 'TaskCancellationRequested'));
  }
  function snapshot() {
    return { events: model.events.slice(), tasks: Array.from(model.tasks.values(), t => ({ ...t, history: t.history.slice(), spans: t.spans.slice(), markers: markers(t.history) })) };
  }
  let data = $state.raw(snapshot());
  let events = $derived(data.events);
  let tasks = $derived(data.tasks);
  let tree = $derived(taskTree(tasks));
  const folded = new SvelteSet<number>();
  let visibleRows = $derived.by(() => {
    let hiddenBelow = Infinity;
    return tree.filter(row => {
      if (row.depth > hiddenBelow) return false;
      hiddenBelow = folded.has(row.task.id) ? row.depth : Infinity;
      return true;
    });
  });
  function toggleBranch(id: number) {
    if (folded.has(id)) folded.delete(id);
    else folded.add(id);
  }
  let duration = $derived(Math.max(1, events.at(-1)?.at ?? 0));
  let bursts = $derived(activity(events, duration));
  let activeBurst = $derived(bursts.find(b => position >= b.first.index && position <= b.last.index));
  let overviewWidth = $state(600);
  let bins = $derived(histogram(events, duration, Math.max(1, Math.floor(overviewWidth / 4))));
  let brush: { id: number; x: number; at: number; scrub: boolean; dragged: boolean } | null = null;
  let visibleEvents = $derived(events.filter(e => e.at >= viewStart && e.at <= viewEnd));
  let firstVisible = $derived(visibleEvents[0]?.index ?? 0);
  let lastVisible = $derived(visibleEvents.at(-1)?.index ?? -1);
  let eventPage = $derived(firstVisible + 20 * Math.floor(Math.max(0, Math.min(position, lastVisible) - firstVisible) / 20));

  function overviewTime(e: MouseEvent) {
    const bounds = (e.currentTarget as HTMLElement).getBoundingClientRect();
    return Math.round(Math.max(0, Math.min(1, (e.clientX - bounds.left) / bounds.width)) * duration);
  }
  function startBrush(e: PointerEvent) {
    if (brush || e.button !== 0) return;
    pause();
    live = false;
    brush = { id: e.pointerId, x: e.clientX, at: overviewTime(e), scrub: e.target instanceof Element && !!e.target.closest(".overview-cursor"), dragged: false };
    (e.currentTarget as HTMLElement).setPointerCapture(e.pointerId);
  }
  function updateBrush(e: PointerEvent) {
    if (!brush || brush.id !== e.pointerId) return;
    if (!brush.dragged && Math.abs(e.clientX - brush.x) < 3) return;
    brush.dragged = true;
    const at = overviewTime(e);
    if (brush.scrub) seek(at);
    else setView(Math.min(at, brush.at), Math.abs(at - brush.at));
  }
  function finishBrush(e: PointerEvent) {
    if (!brush || brush.id !== e.pointerId) return;
    updateBrush(e);
    if (brush.dragged) {
      if (cursor < viewStart || cursor > viewEnd) move(visibleEvents[0]?.at ?? viewStart);
    } else {
      seek(overviewTime(e));
    }
    brush = null;
  }
  function zoomToPeak(e: MouseEvent) {
    const at = overviewTime(e);
    const bin = bins[Math.min(bins.length - 1, Math.floor(at / duration * bins.length))];
    const burst = bursts.find(b => b.first.index <= bin.first && bin.first <= b.last.index);
    if (burst) focusBurst(burst);
  }
  function focusBurst(burst: Burst) {
    inspect(burst.first);
    const span = Math.max(100_000, burst.last.at - burst.first.at);
    setView(burst.first.at - span * 0.08, span * 1.16);
  }
  function eventSummary(e: Entry) {
    const owner = model.tasks.get(e.id);
    if (e.event === 'TaskCreated' && e.parent !== null) return '#' + e.parent + ' created #' + e.id + ' · ' + (owner?.name ?? '');
    return describe(e);
  }
  let selected = $state(0);
  let position = $state(-1);
  let cursor = $state(0);
  let fileName = $state('');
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
      folded.clear();
      pause();
      drag = null;
      selected = events[0]?.id ?? 0;
      cursor = 0;
      position = events.length ? 0 : -1;
      setView(0, duration);
    } else if (full) setView(0, duration);
    if (!selected && events.length) selected = events[0].id;
    if (live && events.length) move(events.at(-1)!.at);
  }
  function describe(entry: Entry) { return describeEvent(entry, model.tasks); }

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
      const firstWork = bursts.slice(1).find(b => b.createsTask);
      if (firstWork && duration > 1e9) focusBurst(firstWork);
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
  let speed = $state(0.1);
  let frame = 0;
  let viewStart = $state(0);
  let width = $state(1);
  let viewEnd = $derived(viewStart + width);
  let minWidth = $derived(Math.min(1_000, duration));
  let drag = $state<{ id: number; start: number; end: number } | null>(null);

  function percent(time: number) {
    return (time - viewStart) / width * 100;
  }
  function setView(start: number, size: number) {
    width = Math.min(duration, Math.max(minWidth, Math.round(size)));
    viewStart = Math.max(0, Math.min(duration - width, Math.round(start)));
  }
  function zoom(factor: number) {
    const anchor = cursor >= viewStart && cursor <= viewEnd ? cursor : viewStart + width / 2;
    const size = Math.min(duration, Math.max(minWidth, width * factor));
    setView(anchor - size / 2, size);
  }
  function pan(fraction: number) {
    live = false;
    pause();
    setView(viewStart + fraction * width, width);
  }

  function trackpad(chart: HTMLElement) {
    const ruler = chart.querySelector<HTMLElement>('.ruler')!;
    let pinch: { width: number; anchor: number; fraction: number } | null = null;

    function fractionAt(x: number) {
      const bounds = ruler.getBoundingClientRect();
      return Math.max(0, Math.min(1, (x - bounds.left) / bounds.width));
    }
    function scaleAt(anchor: number, fraction: number, size: number) {
      const clamped = Math.max(minWidth, Math.min(duration, size));
      setView(anchor - fraction * clamped, clamped);
    }
    function wheel(event: WheelEvent) {
      if (drag || !(event.target instanceof Element) || !event.target.closest('.track, .ruler')) return;
      const pixels = ruler.clientWidth;
      const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? pixels : 1;
      if (event.ctrlKey || event.metaKey) {
        event.preventDefault();
        if (pinch) return;
        pause();
        const fraction = fractionAt(event.clientX);
        scaleAt(viewStart + fraction * width, fraction, width * Math.exp(event.deltaY * unit / 100));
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
      if (drag || !(event.target instanceof Element) || !event.target.closest('.track, .ruler')) return;
      event.preventDefault();
      pause();
      const fraction = fractionAt((event as Gesture).clientX);
      pinch = { width, fraction, anchor: viewStart + fraction * width };
    }
    function gestureChange(event: Event) {
      if (!pinch) return;
      event.preventDefault();
      const scale = (event as Gesture).scale;
      if (scale > 0) scaleAt(pinch.anchor, pinch.fraction, pinch.width / scale);
    }
    function gestureEnd(event: Event) {
      if (pinch) event.preventDefault();
      pinch = null;
    }
    const listeners = new AbortController();
    const options = { passive: false, signal: listeners.signal };
    chart.addEventListener('wheel', wheel, options);
    chart.addEventListener('gesturestart', gestureStart, options);
    chart.addEventListener('gesturechange', gestureChange, options);
    chart.addEventListener('gestureend', gestureEnd, options);
    return { destroy: () => listeners.abort() };
  }
  function reveal(time: number) {
    if (time < viewStart || time > viewEnd) setView(time - width / 2, width);
  }
  function pointerTime(event: PointerEvent) {
    const bounds = (event.currentTarget as HTMLElement).getBoundingClientRect();
    const fraction = Math.max(0, Math.min(1, (event.clientX - bounds.left) / bounds.width));
    return Math.round(viewStart + fraction * width);
  }
  function beginRange(event: PointerEvent) {
    if (drag || event.button !== 0) return;
    pause();
    live = false;
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
    const time = pointerTime(event);
    drag = { id: event.pointerId, start: time, end: time };
  }
  function endRange(event: PointerEvent) {
    if (drag?.id !== event.pointerId) return;
    const end = pointerTime(event);
    const size = Math.abs(end - drag.start);
    const pixels = size / width * (event.currentTarget as HTMLElement).clientWidth;
    if (pixels >= 4) {
      const start = Math.min(drag.start, end);
      setView(start, size);
      if (cursor < viewStart || cursor > viewStart + width) move(start);
    } else {
      seek(end);
    }
    drag = null;
  }
  let task = $derived(tasks.find(t => t.id === selected)!);
  let current = $derived(task?.history.findLast(e => e.index <= position));
  let status = $derived(phase(task?.history.findLast(e => e.index <= position && e.event !== 'TaskCancellationRequested')));
  let cancellation = $derived(task?.history.findLast(e => e.index <= position && e.event === 'TaskCancellationRequested'));

  const outcomeSymbols = { Failed: '!', Cancelled: '×', Returned: '✓' };

  function eventTone(entry?: Entry) {
    if (entry?.event === 'TaskCancellationRequested') return 'cancelled';
    if (entry?.event === 'TaskEnded') return entry.outcome.toLowerCase();
    if (entry?.event === 'TaskBodyEnded' && entry.error) return 'failed';
  }

  function pause() {
    cancelAnimationFrame(frame);
    playing = false;
  }
  function move(value: number) {
    reveal(value);
    cursor = value;
    position = events.findLastIndex(e => e.at <= value);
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
    reveal(entry.at);
    cursor = entry.at;
  }
  function step(direction: number) {
    inspect(events[Math.max(0, Math.min(events.length - 1, position + direction))]);
  }
  function play() {
    live = false;
    if (playing) return pause();
    if (cursor >= duration) move(0);
    playing = true;
    let last = performance.now();
    function tick(now: number) {
      move(Math.min(duration, cursor + (now - last) * speed * 1_000_000));
      last = now;
      if (cursor === duration) pause();
      else frame = requestAnimationFrame(tick);
    }
    frame = requestAnimationFrame(tick);
  }
  function handleShortcut(event: KeyboardEvent) {
    if (!events.length || event.defaultPrevented || event.isComposing || event.altKey || event.ctrlKey || event.metaKey) return;
    const target = event.target;
    if (target instanceof HTMLElement && (target.isContentEditable || target.closest('select, textarea, input:not([type="range"])'))) return;

    if (event.shiftKey && event.key !== 'ArrowLeft' && event.key !== 'ArrowRight' && event.key !== '+') return;

    switch (event.key) {
      case ' ':
        if (target instanceof HTMLElement && target.closest('button, a[href]')) return;
        if (!event.repeat) play();
        break;
      case 'ArrowLeft':
      case 'ArrowRight': {
        const direction = event.key === 'ArrowLeft' ? -1 : 1;
        if (event.shiftKey) inspect(direction < 0 ? events[0] : events[events.length - 1]);
        else step(direction);
        break;
      }
      case '+': case '=': zoom(0.5); break;
      case '-': zoom(2); break;
      case '[': pan(-0.25); break;
      case ']': pan(0.25); break;
      case '0': setView(0, duration); break;
      case 'Home': inspect(events[0]); break;
      case 'End': inspect(events[events.length - 1]); break;
      default: return;
    }
    event.preventDefault();
  }

  onDestroy(() => { pause(); stopWatch(); });
</script>

<svelte:window onkeydown={handleShortcut} />

<section class="workspace">
  {#if pathHint && !fileName}<p>Select this recording in the file picker: <code>{pathHint}</code></p>{/if}
  <div class="sources">
    <img class="brand" src={logo} alt="Thesis">
    <input hidden type="file" bind:this={input} onchange={() => { const file = input.files?.[0]; input.value = ''; if (file) openFile(file); }} />
    <button onclick={() => input.click()}>Open file…</button>
    {#if !fileName && recent}
      <button onclick={() => recent && reopen(recent)}>{recent.kind === 'watch' ? 'Resume watching' : 'Reopen'} {recent.name}</button>
    {/if}
    {#if watching}
      <button onclick={() => { stopWatch(); sourceLabel = 'Watch stopped'; }}>Stop watching</button>
      <label><input type="checkbox" bind:checked={live} onchange={() => { pause(); if (live && events.length) move(events.at(-1)!.at); }} /> Follow latest</label>
    {:else}
      <button disabled={!canWatch} onclick={() => watchFile()}>Watch file…</button>
      {#if !canWatch}<span>Open in Chrome or Edge to watch a local file.</span>{/if}
    {/if}
    {#if fileName}<span class="offline"><i></i> {sourceLabel}</span>{/if}
  </div>
  {#if message}<p role="alert">{message}</p>{/if}
  {#if fileName}
  <div class="intro"><div><h1>{fileName}</h1>{#if Number.isFinite(startTime)}<p>Начало записи · <time datetime={start} title={start}>{localDate.format(startTime)}</time></p>{/if}</div><div class="stats"><div><b>{ms(events.at(-1)?.at ?? 0)} <small>ms</small></b><span>Duration</span></div><div><b>{tasks.length}</b><span>Tasks</span></div></div></div>
  {#if !events.length}<p>{watching ? 'Waiting for complete events…' : 'This recording contains no events.'}</p>{:else}
  <section class="panel">
    <div class="panelhead"><h2>Task timeline</h2><div class="legend"><span><i class="solid"></i>Running</span><span><i class="line"></i>Suspended</span><span data-tone="cancelled">⚑ Cancel request</span><span data-tone="cancelled">× Cancelled</span><span data-tone="failed">! Failed</span><span data-tone="returned">✓ Returned</span></div></div>
    <div class="controls">
    <div class="transport">
      <button class="play" aria-label={playing ? 'Pause' : 'Play recording'} onclick={play}>{playing ? 'Ⅱ' : '▶'}</button>
      <button aria-label="Previous event" onclick={() => step(-1)}>‹</button>
      <button aria-label="Next event" onclick={() => step(1)}>›</button>
      <output>{Math.floor(ms(cursor))} ms</output>
      <select aria-label="Playback speed" bind:value={speed}>
        <option value={0.1}>0.1×</option><option value={0.5}>0.5×</option><option value={1}>1×</option>
      </select>
      <div class="zoom-controls" role="group" aria-label="Timeline zoom">
        <button aria-label="Zoom out" disabled={width >= duration} onclick={() => zoom(2)}>−</button>
        <button aria-label="Zoom in" disabled={width <= minWidth} onclick={() => zoom(0.5)}>+</button>
        <button disabled={width >= duration} onclick={() => setView(0, duration)}>Fit recording</button>
      </div>
      <div class="overview-head"><label for="activity">Recording activity</label>
        <select id="activity" value={activeBurst?.first.index} onchange={e => { const b = bursts.find(b => b.first.index === Number(e.currentTarget.value)); if (b) focusBurst(b); }}>
          {#each bursts as b}<option value={b.first.index}>{clockLabel(b.first.at)} · {b.last.index-b.first.index+1} events</option>{/each}
        </select>
      </div>
    </div>
    <div class="shortcuts">
      <span><kbd>+</kbd> <kbd>−</kbd> or <kbd>⌘</kbd>/<kbd>Ctrl</kbd> + wheel to zoom</span>
      <span><kbd>[</kbd> <kbd>]</kbd> or <kbd>Shift</kbd> + wheel to pan</span>
      <span><kbd>0</kbd> Fit recording</span>
      <span><kbd>Space</kbd> Play / pause</span>
      <span><kbd>←</kbd> <kbd>→</kbd> Step by event</span>
      <span><kbd>Shift</kbd> + <kbd>←</kbd> / <kbd>→</kbd> First / last event</span>
    </div>
    </div>
    <div class="scroll"><div class="chart" use:trackpad>
    <div class="row axis"><div class="axisname">TASK TREE</div><div class="ruler" role="group" aria-label="Time ruler" title="Drag or pinch to zoom · Swipe sideways to pan"
      onpointerdown={beginRange} onpointermove={e => { if (drag?.id === e.pointerId) drag.end = pointerTime(e); }}
      onpointerup={endRange} onlostpointercapture={() => drag = null}>
      {#each [0, 25, 50, 75, 100] as tick}<span style:left={tick+'%'}>{ms(Math.round(viewStart + width * tick / 100))} ms</span>{/each}
      {#if drag}<i class="range-preview" style:left={percent(Math.min(drag.start, drag.end))+'%'} style:width={Math.abs(drag.end-drag.start)/width*100+'%'}></i>{/if}
    </div></div>
    {#each visibleRows as { task: item, depth, last, hasChildren } (item.id)}
      <div class="row" class:selected={selected === item.id}>
        <div class="task-label" style:padding-left={'min(' + (6 + depth * 12) + 'px, 65%)'}>
          {#if hasChildren}
            <button class="branch" aria-expanded={!folded.has(item.id)} aria-label={(folded.has(item.id) ? 'Expand ' : 'Collapse ') + item.name + ' (#' + item.id + ')'}
              onclick={() => toggleBranch(item.id)}><span aria-hidden="true">{folded.has(item.id) ? '▸' : '▾'}</span></button>
          {:else}
            <span class="tree" aria-hidden="true">{depth === 0 ? '◇' : last ? '└' : '├'}</span>
          {/if}
          <button class="task" aria-pressed={selected === item.id} onclick={() => selected = item.id} title={item.name + ' (#' + item.id + ')'}>
            {item.name}
            {#if item.name === '#'+item.id && item.location}<small>{item.location.file.split('/').at(-1)}:{item.location.line}</small>{/if}
          </button>
        </div>
        <div class="track">
          {#each item.spans as span}
            {#if span.end > span.start.at && span.end > viewStart && span.start.at < viewEnd}
              <button class="slice" class:wait={span.start.event === 'TaskSuspended'} class:idle={['TaskCreated','TaskBodyEnded'].includes(span.start.event)}
                style:left={percent(Math.max(viewStart, span.start.at))+'%'} style:width={(Math.min(viewEnd, span.end)-Math.max(viewStart, span.start.at))/width*100+'%'}
                title={phase(span.start)+' · '+ms(Math.min(duration, span.end)-span.start.at)+' ms'}
                aria-label={item.name+' '+span.start.event} onclick={() => inspect(span.start)}></button>
            {/if}
          {/each}
          {#each item.markers as group}
            {@const e = group.at(-1)!}
            {#if e.at >= viewStart && e.at <= viewEnd}
              {@const label = group.map(entry => entry.event).join(' → ')}
              <button class="marker" data-tone={eventTone(e)}
                style:left={percent(e.at)+'%'} title={label} aria-label={item.name+' · '+label}
                onclick={() => inspect(group[(group.findIndex(entry => entry.index === position) + 1) % group.length])}>
                {e.event === 'TaskEnded' ? outcomeSymbols[e.outcome] : e.event === 'TaskCancellationRequested' ? '⚑' : ''}{group.length > 1 ? group.length : ''}
              </button>
            {/if}
          {/each}
          {#if cursor >= viewStart && cursor <= viewEnd}<i class="needle" style:left={percent(cursor)+'%'}></i>{/if}
        </div>
      </div>
    {/each}
    </div></div>
    <div class="overview">
      <div class="overview-track" role="slider" tabindex="0" aria-label="Recording position" aria-valuemin={0} aria-valuemax={duration}
        aria-valuenow={Math.round(cursor)} aria-valuetext={clockLabel(cursor)} ondblclick={zoomToPeak}
        bind:clientWidth={overviewWidth} onpointerdown={startBrush} onpointermove={updateBrush}
        onpointerup={finishBrush} onlostpointercapture={() => brush = null}>
        {#each bins as bin}
          <i class="activity-bin" data-tone={bin.tone || undefined} style:height={bin.height+'%'}></i>
        {/each}
        <i class="overview-window" style:left={viewStart/duration*100+'%'} style:width={width/duration*100+'%'}></i>
        <i class="overview-cursor" style:left={cursor/duration*100+'%'}></i>
      </div>
      <div class="overview-ends"><span>0 ms</span><span>Click to seek · Drag to select · {clockLabel(viewStart)} – {clockLabel(viewEnd)}</span><span>{clockLabel(duration)}</span></div>
    </div>

  </section>
  <div class="event-workspace">
    {#if events.length}
      <section class="panel">
        <div class="panelhead"><h2>Events in selection</h2><code>{visibleEvents.length} events</code></div>
        {#each events.slice(eventPage, Math.min(eventPage+20, lastVisible+1)) as e}
          <button class="event" class:active={position === e.index} onclick={() => inspect(e)}>
            <time>{clockLabel(e.at)}</time><strong>#{e.id} {e.event.replace('Task', '')}</strong><span>{eventSummary(e)}</span>
          </button>
        {/each}
        {#if visibleEvents.length > 20}
          <div class="sources"><button disabled={eventPage === firstVisible} onclick={() => inspect(events[eventPage-20])}>Previous events</button>
          <button disabled={eventPage+20 > lastVisible} onclick={() => inspect(events[eventPage+20])}>Next events</button></div>
        {/if}
      </section>
    {/if}
    {#if task}<section class="panel inspector">
      <div class="panelhead"><h2>Task inspector</h2><code>#{task.id}</code></div>
      <div class="details">
        <div><div class="eyebrow">SELECTED TASK</div><h3>{task.name}</h3><code>{task.location ? task.location.file + ':' + task.location.line : 'Location unavailable'}</code></div>
        <div><div class="eyebrow">AT {Math.floor(ms(cursor))} MS</div><h3 class="status" data-tone={status.toLowerCase()}>{status}</h3>
          {#if cancellation}<span data-tone="cancelled">{describe(cancellation)}</span>{/if}
        </div>
        <div><div class="eyebrow">LATEST EVENT</div><h4 data-tone={eventTone(current)}>{current?.event ?? 'Pending'}</h4><span data-tone={eventTone(current)}>{current ? describe(current) : 'Awaiting creation'}</span></div>
      </div>
      <div class="panelhead"><h2>Task events</h2><code>{task.history.length} events</code></div>
      {#each task.history as e}
        <button class="event" class:active={current === e} onclick={() => inspect(e)}>
          <time>{ms(e.at)} ms</time><strong data-tone={eventTone(e)}>{e.event}</strong><span>{describe(e)}</span>
        </button>
      {/each}
    </section>{/if}
  </div>
  {/if}
  {:else}<p>Select a trace file to start, or <a href={example} download="catalog.ndjson">download the example recording</a>.</p>{/if}
</section>
