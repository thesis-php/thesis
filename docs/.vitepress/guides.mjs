import { mkdir, readdir, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { icons } from '@iconify-json/lucide';

const directory = resolve('.generated');

export function componentIcon(name) {
  return `<svg class="component-icon" aria-hidden="true" width="16" height="16" viewBox="0 0 24 24">${icons.icons[name].body}</svg>`;
}

async function writePage(route, body) {
  const file = resolve(directory, '.' + route, 'index.md');
  await mkdir(dirname(file), { recursive: true });
  await writeFile(file, body);
}

export async function prepareGuides(packages) {
  await rm(directory, { recursive: true, force: true });
  await writePage('/project/contributing/', '<!--@include: @/../../CONTRIBUTING.md-->\n');
  await writePage('/project/security/', '<!--@include: @/../../SECURITY.md-->\n');
  const sidebar = [];
  for (const { dir, icon } of packages) {
    const readme = await readFile('../packages/' + dir + '/README.md', 'utf8');
    const [header, body] = readme.split('<!-- #endregion repository -->');
    if (!body?.trim()) throw new Error('Missing guide in packages/' + dir + '/README.md');
    const source = `@/../../packages/${dir}`;
    const start = header.split('\n').length + 1;
    const sections = [
      '---\ntitleTemplate: false\n---',
      `<!--@include: ${source}/README.md#title-->`,
      `<!--@include: ${source}/README.md#badges-->\n{style="display: flex; flex-wrap: wrap; gap: 4px"}`,
      `<!--@include: ${source}/README.md{${start},}-->`,
    ];
    if (existsSync(`../packages/${dir}/docs/reference.md`)) {
      sections.push(`<!--@include: ${source}/docs/reference.md-->`);
    }
    sections.push('[Changelog](CHANGELOG.md)');
    await writePage('/' + dir + '/', sections.join('\n\n') + '\n');
    const overview = '/' + dir + '/';
    const item = { text: componentIcon(icon) + ' ' + dir, link: overview };
    const chapters = resolve('../packages', dir, 'docs/chapters');
    if (existsSync(chapters)) {
      item.collapsed = true;
      item.items = [{ text: 'Overview', link: overview }];
      for (const file of (await readdir(chapters)).sort()) {
        const match = /^\d+-(.+)\.md$/.exec(file);
        if (!match) continue;
        const chapter = await readFile(resolve(chapters, file), 'utf8');
        const title = chapter.match(/^# (.+)$/m)?.[1];
        if (!title) throw new Error('Missing chapter title in ' + file);
        const link = overview + match[1] + '/';
        await writePage(link, `<!--@include: ${source}/docs/chapters/${file}-->\n`);
        item.items.push({ text: title, link });
      }
      delete item.link;
    }
    sidebar.push(item);
    const assets = resolve('../packages', dir, 'assets');
    if (existsSync(assets)) {
      await symlink(assets, resolve(directory, dir, 'assets'), 'dir');
    }
  }
  const guides = [];
  for (const file of (await readdir('guides')).sort()) {
    if (!file.endsWith('.md')) continue;
    const body = await readFile(resolve('guides', file), 'utf8');
    const title = body.match(/^# (.+)$/m)?.[1];
    if (!title) throw new Error('Missing guide title in ' + file);
    const link = '/guides/' + file.slice(0, -3) + '/';
    await writePage(link, `<!--@include: @/../guides/${file}-->\n`);
    guides.push({ text: title, link });
  }
  const sectionLinks = { guides: guides[0].link, components: '/components/' };
  await writePage(sectionLinks.components, [
    '# Components', '',
    ...packages.map(({ dir, description }) => `- [${dir}](/${dir}/) — ${description}`),
    '',
  ].join('\n'));
  await writePage('/guides/', [
    '---', 'layout: page', 'search: false', 'head:', '  - - meta',
    `    - { http-equiv: refresh, content: "0;url=..${sectionLinks.guides}" }`,
    '---', '', `[Continue](${sectionLinks.guides})`, '',
  ].join('\n'));
  await writePage('/', '---\nlayout: page\ntitle: Thesis — Structured concurrency for PHP\ntitleTemplate: false\n---\n\n<DocsHome />\n');
  return { components: sidebar, guides, sectionLinks };
}
