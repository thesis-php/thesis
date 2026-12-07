<script lang="ts">
  import type { Snippet } from 'svelte';
  import { clockLabel } from './activity';
  import { markerIcon, eventLabel } from './markers';
  import { ms, phase, taskLabel, taskRef, type Entry, type Task } from './recording';
  import type { Navigation } from './navigation.svelte';
  import type { visibleTaskTree } from './taskTree';
  import ChevronRight from '@lucide/svelte/icons/chevron-right';
  import ChevronDown from '@lucide/svelte/icons/chevron-down';
  import Diamond from '@lucide/svelte/icons/diamond';
  import Plus from '@lucide/svelte/icons/plus';
  import X from '@lucide/svelte/icons/x';

  type TimelineTask = Task & { markers: Entry[][] };

  let { visibleRows, navigation, taskById, selectedId, folded, toggleBranch, sourceLink, toggleTask,
    eventTicks, percent, eventTone }: {
    visibleRows: ReturnType<typeof visibleTaskTree<TimelineTask>>;
    navigation: Navigation;
    taskById: Map<number, Task>;
    selectedId?: number;
    folded: ReadonlySet<number>;
    toggleBranch(id: number): void;
    sourceLink: Snippet<[NonNullable<Task['location']>, (string | null)?]>;
    toggleTask(id: number): void;
    eventTicks: number[];
    percent(at: number): number;
    eventTone(entry: Entry): string | undefined;
  } = $props();
</script>

{#each visibleRows as { task: item, depth, last, hasChildren, guides } (item.id)}
  {@const label = taskLabel(item.id, taskById)}
  {@const ref = taskRef(item.id, taskById)}
  <div class="row" data-task-id={item.id} class:selected={selectedId === item.id}>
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
        <button class="task" aria-label={label} data-tip={label} onclick={() => navigation.inspect(item.history[0])}>{item.location ? ref + ' ·' : label}</button>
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
        {@const start = navigation.coordinate(span.start)}
        {@const end = span.end ? navigation.coordinate(span.end) : navigation.duration}
        {#if span.start.event === 'TaskCreated'}
          {#if start >= navigation.viewStart && start <= navigation.viewEnd}
            {@const started = item.history.find(e => e.event === 'TaskStarted')}
            <button class="marker created" style:z-index={2 + span.start.index} style:left={percent(start)+'%'} aria-label={taskLabel(item.id, taskById)+' · Created'}
              data-tip={started ? 'Created · Time to first run: ' + clockLabel(started.at - span.start.at) : 'Created'}
              onclick={() => navigation.inspect(span.start)}><Plus size={12} aria-hidden="true" /></button>
          {/if}
        {:else if span.start.event !== 'TaskBodyEnded' && end > start && end > navigation.viewStart && start < navigation.viewEnd}
          <button class="slice" class:wait={span.start.event === 'TaskSuspended'}
            class:joined-end={span.start.event !== 'TaskSuspended' && span.end && markerIcon(span.end) && end <= navigation.viewEnd}
            style:--span-start={percent(Math.max(navigation.viewStart, start))+'%'} style:--span-end={percent(Math.min(navigation.viewEnd, end))+'%'}
            data-tip={'E'+span.start.number+' · '+phase(span.start)+' · '+ms((span.end?.at ?? navigation.elapsed)-span.start.at)+' ms'}
            aria-label={taskLabel(item.id, taskById)+' · E'+span.start.number+' · '+span.start.event} onclick={() => navigation.inspect(span.start)}></button>
        {/if}
      {/each}
      {#each (navigation.byEvent ? item.history.filter(markerIcon).map(e => [e]) : item.markers) as group}
        {@const e = group.at(-1)!}
        {#if navigation.coordinate(e) >= navigation.viewStart && navigation.coordinate(e) <= navigation.viewEnd}
          {@const label = group.map(entry => 'E' + entry.number + ' ' + eventLabel(entry)).join(' → ')}
          {@const Marker = markerIcon(e)}
          <button class="marker" style:z-index={2 + e.index} data-tone={eventTone(e)}
            style:left={percent(navigation.coordinate(e))+'%'} data-tip={label} aria-label={taskLabel(item.id, taskById)+' · '+label}
            onclick={() => navigation.inspect(group[(group.findIndex(entry => entry.index === navigation.position) + 1) % group.length])}>
            {#if Marker}<Marker size={12} aria-hidden="true" />{/if}{group.length > 1 ? group.length : ''}
          </button>
        {/if}
      {/each}
    </div>
  </div>
{/each}
