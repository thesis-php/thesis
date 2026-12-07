import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright-core';

const viewer = new URL('../../../resources/trace.html', import.meta.url).href;
const fixture = await readFile(new URL('../src/catalog.ndjson', import.meta.url), 'utf8');

async function openViewer(t) {
  const browser = await chromium.launch();
  t.after(() => browser.close());
  const page = await browser.newPage();
  page.setDefaultTimeout(5000);
  return page;
}

async function openSnapshot(page, name, contents = fixture) {
  await page.locator('input[type=file]').setInputFiles({
    name, mimeType: 'text/plain', buffer: Buffer.from(contents),
  });
}

test('selecting a child in the journal expands its branch and keeps selection across scales', async t => {
  const page = await openViewer(t);
  await page.goto(viewer);
  await openSnapshot(page, 'catalog.ndjson');
  await page.getByRole('button', { name: /^Collapse T1/ }).click();
  assert.equal(await page.locator('[data-task-id="2"]').count(), 0);
  await page.getByRole('button', { name: 'Inspect E3', exact: true }).click();
  for (const name of ['By time', 'By time with compressed waits', 'By event']) {
    await page.getByRole('button', { name, exact: true }).click();
    assert.equal(await page.locator('.event.active code').first().textContent(), 'E3');
    assert.equal(await page.locator('.row.selected').getAttribute('data-task-id'), '2');
  }
});

test('a failed open keeps following the previous file', async t => {
  const page = await openViewer(t);
  await page.addInitScript(initial => {
    window.contents = initial;
    window.showOpenFilePicker = async () => [{
      name: 'live.ndjson', getFile: async () => new File([window.contents], 'live.ndjson', { lastModified: 1 }),
    }];
  }, fixture.split('\n').slice(0, 2).join('\n') + '\n');
  await page.goto(viewer);
  await page.getByRole('button', { name: 'Watch file…' }).click();
  await page.getByRole('button', { name: 'Inspect E1', exact: true }).waitFor();
  await openSnapshot(page, 'broken.ndjson', 'invalid');
  await page.getByText(/Line 1:/).waitFor();
  await page.evaluate(next => { window.contents = next; }, fixture);
  await page.getByRole('button', { name: 'Inspect E3', exact: true }).waitFor();
});

test('switching recordings ignores an outstanding read from the previous watch', async t => {
  const page = await openViewer(t);
  await page.addInitScript(initial => {
    let first = true;
    window.showOpenFilePicker = async () => [{
      name: 'previous.ndjson',
      async getFile() {
        if (first) {
          first = false;
          return new File([initial], 'previous.ndjson');
        }
        return new Promise(resolve => {
          window.finishRead = () => resolve(new File([initial + '{"event":"TaskStarted","at":1,"id":99}\n'], 'previous.ndjson'));
        });
      },
    }];
  }, fixture.split('\n').slice(0, 2).join('\n') + '\n');
  await page.goto(viewer);
  await page.getByRole('button', { name: 'Watch file…' }).click();
  await page.waitForFunction(() => typeof window.finishRead === 'function');
  await openSnapshot(page, 'replacement.ndjson');
  await page.getByRole('heading', { name: 'replacement.ndjson' }).waitFor();
  await page.evaluate(async () => {
    window.finishRead();
    await new Promise(requestAnimationFrame);
  });
  assert.equal(await page.locator('[data-task-id="99"]').count(), 0);
  assert.equal(await page.locator('.event').count(), fixture.trim().split('\n').length - 1);
});

test('a new recording on the server clears the previous timeline and follows the last row', async t => {
  const page = await openViewer(t);
  await page.addInitScript(() => {
    window.EventSource = class extends EventTarget {
      constructor() { super(); window.stream = this; }
      close() {}
    };
  });
  await page.route('http://studio.test/', route => route.fulfill({ path: new URL(viewer).pathname, contentType: 'text/html' }));
  await page.goto('http://studio.test/');
  const header = fixture.split('\n')[0];
  await page.evaluate(header => {
    window.stream.dispatchEvent(new MessageEvent('recording', { data: '"first.ndjson"' }));
    const rows = Array.from({ length: 80 }, (_, i) =>
      JSON.stringify({ event: 'TaskStarted', at: i, id: 99 }));
    window.stream.onmessage({ data: JSON.stringify([header, ...rows].join('\n')) });
  }, header);
  await page.waitForFunction(() => document.querySelector('.event-journal')?.scrollTop > 0);
  assert.equal(await page.locator('.event.active code').first().textContent(), 'E80');
  await page.evaluate(contents => {
    window.stream.dispatchEvent(new MessageEvent('recording', { data: '"second.ndjson"' }));
    window.stream.onmessage({ data: JSON.stringify(contents) });
  }, fixture);
  await page.getByRole('heading', { name: 'second.ndjson' }).waitFor();
  assert.equal(await page.locator('[data-task-id="99"]').count(), 0);
  assert.equal(await page.locator('.event').count(), fixture.trim().split('\n').length - 1);
});

test('an error in the watch leaves a pending replacement free to open', async t => {
  const page = await openViewer(t);
  await page.addInitScript(initial => {
    const text = File.prototype.text;
    File.prototype.text = async function () {
      if (this.name === 'slow.ndjson') await new Promise(resolve => { window.finishOpen = resolve; });
      return text.call(this);
    };
    window.showOpenFilePicker = async () => [{
      name: 'live.ndjson',
      getFile: async () => {
        if (window.finishOpen) throw Error('Reader disconnected');
        return new File([initial], 'live.ndjson', { lastModified: 1 });
      },
    }];
  }, fixture);
  await page.goto(viewer);
  await page.getByRole('button', { name: 'Watch file…' }).click();
  await page.getByRole('button', { name: 'Inspect E3', exact: true }).waitFor();
  await openSnapshot(page, 'slow.ndjson');
  await page.getByRole('alert').filter({ hasText: 'Reader disconnected' }).waitFor();
  await page.evaluate(() => window.finishOpen());
  await page.getByRole('heading', { name: 'slow.ndjson' }).waitFor();
});

test('cancelling a picker during startup restores the saved recording', async t => {
  const page = await openViewer(t);
  await page.goto(viewer);
  await openSnapshot(page, 'recent.ndjson');
  await page.getByRole('heading', { name: 'recent.ndjson' }).waitFor();
  await page.waitForFunction(() => new Promise(resolve => {
    const open = indexedDB.open('thesis-async-trace-viewer');
    open.onsuccess = () => {
      const db = open.result;
      const get = db.transaction('recordings').objectStore('recordings').get('last');
      get.onsuccess = () => { db.close(); resolve(get.result?.name === 'recent.ndjson'); };
    };
  }));
  await page.addInitScript(() => {
    window.showOpenFilePicker = () => new Promise((_, reject) => {
      window.cancelPicker = () => reject(new DOMException('Cancelled', 'AbortError'));
    });
    const observer = new MutationObserver(() => {
      const watch = [...document.querySelectorAll('button')].find(button => button.textContent === 'Watch file…');
      if (watch) {
        observer.disconnect();
        watch.click();
      }
    });
    observer.observe(document, { subtree: true, childList: true });
  });
  await page.reload();
  await page.waitForFunction(() => typeof window.cancelPicker === 'function');
  await page.evaluate(() => window.cancelPicker());
  await page.getByRole('heading', { name: 'recent.ndjson' }).waitFor();
});
