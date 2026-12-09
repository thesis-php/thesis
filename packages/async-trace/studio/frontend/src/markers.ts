import ExclamationMark from '@lucide/svelte/icons/exclamation-mark';
import Flag from '@lucide/svelte/icons/flag';
import Hand from '@lucide/svelte/icons/hand';
import Check from '@lucide/svelte/icons/check';
import X from '@lucide/svelte/icons/x';
import Elephant from './Elephant.svelte';
import Play from '@lucide/svelte/icons/play';
import type { Entry } from './recording';

export const outcomeIcons = { Failed: ExclamationMark, Cancelled: X, Returned: Check };

export function markerIcon(entry: Entry) {
  switch (entry.event) {
    case 'TaskCreated': return Elephant;
    case 'TaskStarted': return Play;
    case 'TaskEnded': return outcomeIcons[entry.outcome];
    case 'TaskCancellationRequested': return Hand;
    case 'TaskBodyEnded': return Flag;
  }
}
export function timeMarkers(history: Entry[]) {
  const groups: Entry[][] = [];
  for (const entry of history) {
    const previous = groups.at(-1);
    if (previous && previous[0].at === entry.at) previous.push(entry);
    else groups.push([entry]);
  }
  return groups.filter(group => group.length > 1 || markerIcon(group[0]));
}

export function eventLabel(entry: Entry) {
  return entry.event === 'TaskCancellationRequested' ? 'CancelRequested' : entry.event;
}
