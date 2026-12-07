<script lang="ts">
  import { activity, clockLabel, histogram, overviewTone, type Burst } from './activity';
  import type { Entry } from './recording';
  import type { Navigation } from './navigation.svelte';
  import type { waitScale } from './waitScale';

  let { navigation, visibleEvents, scale, beginInteraction, eventRef, scrollToInterval }: {
    navigation: Navigation;
    visibleEvents: Entry[];
    scale: ReturnType<typeof waitScale>;
    beginInteraction(): void;
    eventRef(index: number): string;
    scrollToInterval(): void;
  } = $props();
  let byEvent = $derived(navigation.byEvent);
  let elapsed = $derived(navigation.elapsed);
  let duration = $derived(navigation.duration);
  let viewStart = $derived(navigation.viewStart);
  let viewEnd = $derived(navigation.viewEnd);
  let cursor = $derived(navigation.cursor);
  let position = $derived(navigation.position);
  let width = $derived(navigation.width);
  let minWidth = $derived(navigation.minWidth);
  let bursts = $derived(activity(visibleEvents, elapsed));
  let overviewWidth = $state(600);
  let overviewDuration = $derived(scale.display(duration));
  let overviewStart = $derived(scale.display(viewStart) / overviewDuration * 100);
  let overviewEnd = $derived(scale.display(viewEnd) / overviewDuration * 100);
  let bins = $derived(byEvent ? [] : histogram(visibleEvents, overviewDuration,
    Math.max(1, Math.floor(overviewWidth / 4)), e => scale.display(Number(e.at))));
  let overviewMarks = $derived(byEvent ? visibleEvents.flatMap(e => {
    const tone = overviewTone(e);
    return tone ? [{ index: e.index, tone }] : [];
  }) : []);
  let brush: { id: number; x: number; at: number; edge: 'start' | 'end' | null; start: number; end: number; dragged: boolean } | null = null;
  let brushTip = $state<{ x: number; y: number } | null>(null);
  function rangeLabel(at: number) {
    if (byEvent) return eventRef(at);
    const digits = Math.max(3, Math.ceil(Math.log10(1e9 / width)) + 1);
    return Number((at / 1e9).toFixed(Math.min(9, digits))) + ' s';
  }

  function clearBrush() {
    brush = null;
    brushTip = null;
  }

  function overviewTime(e: MouseEvent) {
    const bounds = (e.currentTarget as HTMLElement).getBoundingClientRect();
    return Math.round(scale.real(Math.max(0, Math.min(1, (e.clientX - bounds.left) / bounds.width)) * overviewDuration));
  }
  function startBrush(e: PointerEvent) {
    if (brush || e.button !== 0) return;
    beginInteraction();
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
      navigation.setView(start, brush.end - start);
    } else if (brush.edge === 'end') {
      navigation.setView(brush.start, Math.min(duration, brush.end + delta) - brush.start);
    } else navigation.setView(Math.min(at, brush.at), Math.abs(at - brush.at));
  }
  function finishBrush(e: PointerEvent) {
    if (!brush || brush.id !== e.pointerId) return;
    updateBrush(e);
    if (brush.dragged) {
      scrollToInterval();
    } else if (!brush.edge) {
      navigation.seek(overviewTime(e));
    }
    clearBrush();
  }
  function toggleOverviewZoom(e: MouseEvent) {
    if (width < duration) {
      navigation.setView(0, duration);
      return;
    }
    if (e.target instanceof HTMLElement && e.target.dataset.edge) return;
    const at = overviewTime(e);
    const index = byEvent ? at : bins[Math.min(bins.length - 1, Math.floor(scale.display(at) / overviewDuration * bins.length))].first;
    const burst = bursts.find(b => b.first.index <= index && index <= b.last.index);
    if (burst) focusBurst(burst);
  }
  function focusBurst(burst: Burst) {
    navigation.inspect(burst.first);
    const span = Math.max(byEvent ? 1 : 100_000, navigation.coordinate(burst.last) - navigation.coordinate(burst.first));
    navigation.setView(navigation.coordinate(burst.first) - span * 0.08, span * 1.16);
    scrollToInterval();
  }
</script>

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
