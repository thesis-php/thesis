import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readRecording } from '../src/recording.ts';
import { waitScale } from '../src/waitScale.ts';
const header = JSON.stringify({ format: 'thesis/async-trace', version: '0.1.0', startedAt: '2026-12-07T12:00:00Z' });
function read(...events) {
  return readRecording([header, ...events.map(event => JSON.stringify({ taskId: 1, ...event }))].join('\n')).events;
}

test('unknown records consume a reference without a visible event', () => {
  const events = read(...['TaskStarted', 'FutureEvent', 'TaskResumed'].map(event => ({ event, at: '1' })));
  assert.deepEqual(events.map(e => [e.number, e.index]), [[1, 0], [3, 1]]);
});

test('a header must supply its start time', () => {
  assert.throws(() => readRecording(JSON.stringify({ ...JSON.parse(header), startedAt: '' })), /header/);
});

test('timestamps one nanosecond apart remain ordered after 105 days', () => {
  const start = { event: 'TaskStarted', at: '9072000000000000' };
  const end = { event: 'TaskResumed', at: '9072000000000001' };
  const [first, second] = read(start, end);
  assert.equal(second.at - first.at, 1n);
  assert.throws(() => read(end, start), /timestamp/);
  assert.throws(() => read({ ...start, at: 9072000000000002 }), /timestamp/);
});

test('compressed coordinates round trip inside and outside a wait', () => {
  const scale = waitScale([{ start: 10, end: 40_000_010 }]);
  assert.equal(scale.display(20_000_010), 500_010);
  for (const at of [0, 10, 20_000_010, 40_000_010, 50_000_010]) {
    assert.equal(scale.real(scale.display(at)), at);
  }
});
