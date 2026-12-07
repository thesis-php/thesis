<script lang="ts">
  import type { Snippet } from 'svelte';
  import { clockLabel } from './activity';
  import type { Entry } from './recording';

  let { visibleEvents, position, inspect, fileLink, detail, taskReference, eventLabel }: {
    visibleEvents: Entry[];
    position: number;
    inspect(entry: Entry): void;
    fileLink: Snippet;
    detail: Snippet<[Entry]>;
    taskReference(id: number): string;
    eventLabel(entry: Entry): string;
  } = $props();

  let journal: HTMLDivElement;
  export function scrollJournal(index: number, alignTop = false) {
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
</script>

<section class="panel">
  <div class="panelhead journal-heading">
    <h2>Events <span class="event-count">({visibleEvents.length})</span></h2>
    {@render fileLink()}
  </div>
  <div class="event-journal" bind:this={journal}>
  {#each visibleEvents as e (e.index)}
    <div class="event" data-event-index={e.index} class:active={position === e.index}>
      <code>E{e.number}</code><button class="event-time" tabindex="-1" data-tip={e.at + ' ns'} onclick={() => inspect(e)}><time>{clockLabel(e.at)}</time></button><code>{taskReference(e.taskId)}</code><button class="event-select" aria-label={'Inspect E' + e.number} onclick={() => inspect(e)}>{e.event === 'TaskEnded' ? e.outcome : eventLabel(e).replace(/^Task/, '')}</button><span>{@render detail(e)}</span>
    </div>
  {/each}
  </div>
</section>
