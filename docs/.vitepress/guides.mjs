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

async function componentPages({ dir, icon }, version, overview) {
  const root = version ? `.releases/${dir}/${version}` : `../packages/${dir}`;
  const readme = await readFile(resolve(root, 'README.md'), 'utf8');
  const [header, body] = readme.split('<!-- #endregion repository -->');
  if (!body?.trim() && !version) throw new Error('Missing guide in ' + root);
  const source = `@/../${root}`;
  const start = header.split('\n').length + 1;
  const sections = body?.trim() ? [
    '---\ntitleTemplate: false\n---',
    `<!--@include: ${source}/README.md#title-->`,
    `<!--@include: ${source}/README.md#badges-->\n{style="display: flex; flex-wrap: wrap; gap: 4px"}`,
    `<!--@include: ${source}/README.md{${start},}-->`,
  ] : [`<!--@include: ${source}/README.md-->`];
  if (existsSync(resolve(root, 'docs/reference.md'))) {
    sections.push(`<!--@include: ${source}/docs/reference.md-->`);
  }
  sections.push('[Changelog](CHANGELOG.md)');
  await writePage(overview, sections.join('\n\n') + '\n');
  const item = { text: componentIcon(icon) + ' ' + dir, link: overview };
  const chapters = resolve(root, 'docs/chapters');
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
  const assets = resolve(root, 'assets');
  if (existsSync(assets)) {
    await symlink(assets, resolve(directory, '.' + overview, 'assets'), 'dir');
  }
  return item;
}

export async function prepareGuides(packages, base) {
  await rm(directory, { recursive: true, force: true });
  await writePage('/project/contributing/', '<!--@include: @/../../CONTRIBUTING.md-->\n');
  await writePage('/project/security/', '<!--@include: @/../../SECURITY.md-->\n');
  const versions = JSON.parse(await readFile('.releases/versions.json', 'utf8'));
  const sidebar = [];
  const routes = {};
  const defaults = {};
  for (const pkg of packages) {
    const root = '/' + pkg.dir + '/';
    const tags = versions[pkg.dir];
    const defaultVersion = process.env.THESIS_DOCS_DEV === '1' ? 'dev' : tags.find(tag => !tag.includes('-')) ?? 'dev';
    const choices = [...tags, 'dev'];
    defaults[pkg.dir] = root + defaultVersion + '/';
    for (const version of choices) {
      const overview = root + version + '/';
      const item = await componentPages(pkg, version === 'dev' ? null : version, overview);
      routes[overview] = { selected: version, item };
      if (version !== defaultVersion) continue;
      sidebar.push(item);
      for (const { link } of item.items ?? [item]) {
        const alias = root + link.slice(overview.length);
        await writePage(alias, [
          '---', 'layout: page', 'search: false', 'sidebar: false',
          'head:', '  - - noscript', '    - {}',
          `    - '<meta http-equiv="refresh" content="0;url=${base}${link.slice(1)}">'`, '---',
          '', '<script setup>',
          "import { onMounted } from 'vue';",
          "import { withBase } from 'vitepress';",
          `onMounted(() => location.replace(withBase('${link}') + location.search + location.hash));`,
          '</script>', '', `[Continue](${link})`, '',
        ].join('\n'));
      }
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
    ...packages.map(({ dir, description }) => `- [${dir}](${defaults[dir]}) — ${description}`),
    '',
  ].join('\n'));
  await writePage('/guides/', [
    '---', 'layout: page', 'search: false', 'head:', '  - - meta',
    `    - { http-equiv: refresh, content: "0;url=..${sectionLinks.guides}" }`,
    '---', '', `[Continue](${sectionLinks.guides})`, '',
  ].join('\n'));
  await writePage('/', '---\nlayout: page\ntitle: Thesis — Structured concurrency for PHP\ntitleTemplate: false\n---\n\n<DocsHome />\n');
  return { components: sidebar, guides, sectionLinks, versions, routes };
}
