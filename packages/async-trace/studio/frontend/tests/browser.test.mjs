import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { chromium } from 'playwright-core';

const template = await readFile(new URL('../../../resources/trace.html', import.meta.url), 'utf8');
const fixture = await readFile(new URL('./catalog.jsonl', import.meta.url), 'utf8');

async function openViewer(t, contents = fixture, mount = null) {
  const browser = await chromium.launch();
  t.after(() => browser.close());
  const page = await browser.newPage();
  page.setDefaultTimeout(5000);
  const dir = await mkdtemp(join(tmpdir(), 'trace-studio-'));
  t.after(() => rm(dir, { recursive: true, force: true }));
  const path = join(dir, 'catalog.html');
  const data = JSON.stringify({ name: 'catalog.jsonl', contents, mount }).replaceAll('<', '\\u003c');
  await writeFile(path, template.replace('<!-- embedded recording -->',
    () => '<script type="application/json" id="trace-data">' + data + '</script>'));
  await page.goto(pathToFileURL(path).href);
  return page;
}

test('selecting a child in the journal expands its branch and keeps selection across scales', async t => {
  const page = await openViewer(t);
  await page.getByRole('button', { name: /^Collapse T1/ }).click();
  assert.equal(await page.locator('[data-task-id="2"]').count(), 0);
  await page.getByRole('button', { name: 'Inspect E3', exact: true }).click();
  for (const name of ['By time', 'By time with compressed waits', 'By event']) {
    await page.getByRole('button', { name, exact: true }).click();
    if (name !== 'By event') {
      const track = page.locator('[data-task-id="1"] .track');
      await track.getByRole('button', { name: /E1 TaskCreated → E2 TaskStarted/ }).waitFor();
      assert.equal(await track.locator('.marker.created').count(), 0);
    }
    assert.equal(await page.locator('.event.active code').first().textContent(), 'E3');
    assert.equal(await page.locator('.row.selected').getAttribute('data-task-id'), '2');
  }
});

test('source links use the embedded mount and the journal uses the opened snapshot directory', async t => {
  const page = await openViewer(t, fixture, { host: '/host project', local: '/app' });
  const link = page.locator('a[href="phpstorm://open?file=%2Fhost%20project%2Findex.php&line=12"]').first();
  assert.equal(await link.getAttribute('data-tip'), '/host project/index.php:12');
  const journal = await page.getByRole('link', { name: 'catalog.jsonl' }).getAttribute('href');
  assert.equal(new URL(journal).searchParams.get('file'), new URL(page.url()).pathname.replace(/\.html$/, '.jsonl'));
});

test('a recording stopped before its first event opens the empty timeline', async t => {
  const page = await openViewer(t, '');
  await page.getByText('This recording contains no events.', { exact: true }).waitFor();
});

test('keyboard resizes panes and scrolls the zoomed timeline', async t => {
  const page = await openViewer(t);
  const width = page.getByRole('slider', { name: 'Events width' });
  await width.press('Home');
  assert.equal(await width.getAttribute('aria-valuenow'), '35');
  await width.press('ArrowRight');
  assert.equal(await width.getAttribute('aria-valuenow'), '40');
  await width.press('End');
  assert.equal(await width.getAttribute('aria-valuenow'), '75');

  await page.getByRole('button', { name: 'Zoom in', exact: true }).click();
  const bar = page.getByRole('region', { name: 'Scroll timeline' });
  await bar.focus();
  await bar.press('ArrowRight');
  await page.waitForFunction(() => document.querySelector('.plot-scrollbar')?.scrollLeft > 0);
});
