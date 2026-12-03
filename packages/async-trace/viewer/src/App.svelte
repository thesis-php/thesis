<script lang="ts">
  import { onDestroy } from 'svelte';
  import { duration, events, ms, phase, describe, tasks, type Entry } from './demo';

  const initial = events.find(e => e.event === 'TaskEnded' && e.outcome === 'Failed')!;
  let selected = $state(initial.id);
  let position = $state(initial.index);
  let cursor = $state(initial.at);
  let playing = $state(false);
  let speed = $state(0.1);
  let frame = 0;
  let viewStart = $state(0);
  let width = $state(duration);
  let viewEnd = $derived(viewStart + width);
  const minWidth = Math.min(1_000, duration);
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
      if (event.ctrlKey) {
        event.preventDefault();
        if (pinch) return;
        pause();
        const fraction = fractionAt(event.clientX);
        scaleAt(viewStart + fraction * width, fraction, width * Math.exp(event.deltaY * unit / 100));
      } else if (width < duration && Math.abs(event.deltaX) > Math.abs(event.deltaY)) {
        event.preventDefault();
        pan(event.deltaX * unit / pixels);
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
  let current = $derived(task.history.findLast(e => e.index <= position));
  let status = $derived(phase(task.history.findLast(e => e.index <= position && e.event !== 'TaskCancellationRequested')));
  let cancellation = $derived(task.history.findLast(e => e.index <= position && e.event === 'TaskCancellationRequested'));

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
    pause();
    move(value);
  }
  function inspect(entry: Entry) {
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
    if (event.defaultPrevented || event.isComposing || event.altKey || event.ctrlKey || event.metaKey) return;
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

  onDestroy(pause);
</script>

<svelte:window onkeydown={handleShortcut} />

<header><img class="brand" src="thesis-logo.png" alt="Thesis"><span class="divider">/</span> Trace Studio <span class="offline"><i></i> Local recording</span></header>
<section class="workspace">
  <div class="intro"><div><div class="eyebrow">TRACE RECORDING</div><h1>Catalog request</h1><p><code>GET /catalog</code><span>·</span> Hardcoded demo</p></div><div class="stats"><div><b>{ms(duration)} <small>ms</small></b><span>Duration</span></div><div><b>{tasks.length}</b><span>Tasks</span></div></div></div>
  <section class="panel">
    <div class="panelhead"><h2>Task timeline</h2><div class="legend"><span><i class="solid"></i>Running</span><span><i class="line"></i>Suspended</span><span data-tone="cancelled">⚑ Cancel request</span><span data-tone="cancelled">× Cancelled</span><span data-tone="failed">! Failed</span><span data-tone="returned">✓ Returned</span></div></div>
    <div class="scroll"><div class="chart" use:trackpad>
    <div class="row axis"><div class="axisname">TASK TREE</div><div class="ruler" role="group" aria-label="Time ruler" title="Drag or pinch to zoom · Swipe sideways to pan"
      onpointerdown={beginRange} onpointermove={e => { if (drag?.id === e.pointerId) drag.end = pointerTime(e); }}
      onpointerup={endRange} onlostpointercapture={() => drag = null}>
      {#each [0, 25, 50, 75, 100] as tick}<span style:left={tick+'%'}>{ms(Math.round(viewStart + width * tick / 100))} ms</span>{/each}
      {#if drag}<i class="range-preview" style:left={percent(Math.min(drag.start, drag.end))+'%'} style:width={Math.abs(drag.end-drag.start)/width*100+'%'}></i>{/if}
    </div></div>
    {#each tasks as item}
      <div class="row" class:selected={selected === item.id}>
        <button class="task" aria-pressed={selected === item.id} onclick={() => selected = item.id} style:padding-left={(item.parent === null ? 14 : item.parent === 0 ? 28 : 48)+'px'}>
          <span class="tree">{item.parent === null ? '◇' : '└'}</span>{item.name}
        </button>
        <div class="track">
          {#each item.spans as span}
            {#if span.end > span.start.at && span.end > viewStart && span.start.at < viewEnd}
              <button class="slice" class:wait={span.start.event === 'TaskSuspended'} class:idle={['TaskCreated','TaskBodyEnded'].includes(span.start.event)}
                style:left={percent(Math.max(viewStart, span.start.at))+'%'} style:width={(Math.min(viewEnd, span.end)-Math.max(viewStart, span.start.at))/width*100+'%'}
                title={phase(span.start)+' · '+ms(span.end-span.start.at)+' ms'}
                aria-label={item.name+' '+span.start.event} onclick={() => inspect(span.start)}></button>
            {/if}
          {/each}
          {#each item.history as e}
            {#if e.at >= viewStart && e.at <= viewEnd && (e.event === 'TaskCancellationRequested' || e.event === 'TaskEnded')}
              <button class="marker" data-tone={eventTone(e)}
                style:left={percent(e.at)+'%'} title={describe(e)} aria-label={item.name+' '+describe(e)}
                onclick={() => inspect(e)}>{e.event === 'TaskCancellationRequested' ? '⚑' : outcomeSymbols[e.outcome]}</button>
            {/if}
          {/each}
          {#if cursor >= viewStart && cursor <= viewEnd}<i class="needle" style:left={percent(cursor)+'%'}></i>{/if}
        </div>
      </div>
    {/each}
    </div></div>
    <div class="transport">
      <button class="play" aria-label={playing ? 'Pause' : 'Play recording'} onclick={play}>{playing ? 'Ⅱ' : '▶'}</button>
      <button aria-label="Previous event" onclick={() => step(-1)}>‹</button>
      <button aria-label="Next event" onclick={() => step(1)}>›</button>
      <output>{Math.floor(ms(cursor))} ms</output>
      <input type="range" aria-label="Recording position" min="0" max={duration} value={cursor} oninput={e => seek(+e.currentTarget.value)} />
      <select aria-label="Playback speed" bind:value={speed}>
        <option value={0.1}>0.1×</option><option value={0.5}>0.5×</option><option value={1}>1×</option>
      </select>
      <div class="zoom-controls" role="group" aria-label="Timeline zoom">
        <button aria-label="Zoom out" disabled={width >= duration} onclick={() => zoom(2)}>−</button>
        <button aria-label="Zoom in" disabled={width <= minWidth} onclick={() => zoom(0.5)}>+</button>
        <button disabled={width >= duration} onclick={() => setView(0, duration)}>Fit recording</button>
      </div>
    </div>
    <div class="shortcuts">
      <span><kbd>+</kbd> <kbd>−</kbd> Zoom</span>
      <span><kbd>[</kbd> <kbd>]</kbd> Pan</span>
      <span><kbd>0</kbd> Fit recording</span>
      <span><kbd>Space</kbd> Play / pause</span>
      <span><kbd>←</kbd> <kbd>→</kbd> Step by event</span>
      <span><kbd>Shift</kbd> + <kbd>←</kbd> / <kbd>→</kbd> First / last event</span>
    </div>
  </section>
  <section class="panel inspector">
    <div class="panelhead"><h2>Task inspector</h2><code>#{task.id}</code></div>
    <div class="details">
      <div><div class="eyebrow">SELECTED TASK</div><h3>{task.name}</h3><code>{describe(task)}</code></div>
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
  </section>
</section>
