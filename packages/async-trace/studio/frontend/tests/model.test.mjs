import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Recording } from '../src/recording.ts';
import { waitScale } from '../src/waitScale.ts';
import { readAppend } from '../src/source.ts';

test('unknown records consume a reference without a visible event', () => {
  const recording = new Recording();
  recording.append('{"format":"thesis/async-trace","version":"0.1.0","$schema":"https://raw.githubusercontent.com/thesis-php/async-trace/main/resources/trace-0.1.0.schema.json","startedAt":"now"}');
  for (const event of ['TaskStarted', 'FutureEvent', 'TaskResumed']) {
    recording.append(JSON.stringify({ taskId: 1, at: '1', event }));
  }
  assert.deepEqual(recording.events.map(e => [e.number, e.index]), [[1, 0], [3, 1]]);
});

test('timestamps one nanosecond apart remain ordered after 105 days', () => {
  const recording = new Recording();
  recording.append('{"format":"thesis/async-trace","version":"0.1.0","$schema":"https://raw.githubusercontent.com/thesis-php/async-trace/main/resources/trace-0.1.0.schema.json","startedAt":"now"}');
  const append = at => recording.append(JSON.stringify({ event: 'TaskStarted', taskId: 1, at }));
  append('9072000000000000');
  append('9072000000000001');
  assert.equal(recording.events[1].at - recording.events[0].at, 1n);
  assert.throws(() => append('9072000000000000'), /timestamp/);
  assert.throws(() => append(9072000000000002), /timestamp/);
});

test('a partial UTF-8 character is read once the line is complete', async () => {
  const bytes = new TextEncoder().encode('a\nπ\n');
  const first = await readAppend(new File([bytes.slice(0, 3)], 'trace'), 0);
  assert.deepEqual(first, { text: 'a\n', offset: 2 });
  assert.deepEqual(await readAppend(new File([bytes], 'trace'), first.offset), { text: 'π\n', offset: 5 });
});

test('compressed coordinates round trip inside and outside a wait', () => {
  const scale = waitScale([{ start: 10, end: 40_000_010 }]);
  assert.equal(scale.display(20_000_010), 500_010);
  for (const at of [0, 10, 20_000_010, 40_000_010, 50_000_010]) {
    assert.equal(scale.real(scale.display(at)), at);
  }
});
