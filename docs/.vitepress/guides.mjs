import { mkdir, readdir, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { icons } from '@iconify-json/lucide';

const directory = resolve('.generated');

// The elephant and magnifying glass from phpstan.org, redrawn on Lucide's 24px grid.
const phpstanIcon = `<g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
  <path d="M2.4 12.5C1.1 8.3 4.2 1.6 7.2 2.2l1.5.8M8 3.5c2.7-1.8 5.8-1.8 8.4 0"/>
  <path d="M16 3.2c2.5-3.7 7.5 3.4 6 8.7-.8 3.4-4.2 4.6-5.3 1.4M18 7.2c.3 3.1 0 5-1.4 6.2-1.9 4.3-3.7 8.3-7.2 8.3-2.3 0-4.1-2.4-5.9-5.4-1.2-2.2.5-4 2.4-2.6l3 2.6"/>
  <circle cx="9" cy="8.8" r="3.6"/><path d="m7.7 12.2-1 2.3m8-6.1q.6-.8 1.2 0"/>
</g>`;

// The elephant chef from php-testo.github.io/logo-full.svg, simplified for the sidebar.
const testoIcon = `<g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
  <path d="M9 7V5.5a1.8 1.8 0 1 1 .7-3.4 2.8 2.8 0 0 1 4.6 0 1.8 1.8 0 1 1 .7 3.4V7"/>
  <path d="M8.4 8.6C5.6 5.5 1.5 7.4 2 11c.2 1.2 1.4 2.5 2.8 3.8M15.7 8.6c3.2-3.3 7.2-1.3 6.3 2.5-.3 1.3-1.6 3-2.8 4.3-1 1.1-2.4.6-3-1"/>
  <path d="M8 13.7c-1.6-3.2.1-6.2 4-6.2 3 0 4.8 1.7 4.8 4.8 0 3.5-3.2 6-6.5 6-2.8 0-4.6-1.3-5-2.9 1.8 1 3.8.7 4.6-1.3"/>
  <path d="M10.5 11.4h.01m3.5 0h.01M5 19v.8A1.2 1.2 0 0 0 6.2 21h11.6a1.2 1.2 0 0 0 1.2-1.2v-1.6a1.2 1.2 0 0 0-1.2-1.2H17M2 19h3m14 0h3"/>
</g>`;

// The two blades of grass from twig.symfony.com, with larger eye cutouts for the 16px sidebar.
const twigIcon = `<g fill="currentColor" fill-rule="evenodd">
  <path d="M1.2 3C5-3 10 4 10 13q1.5-3 4-3.5c1-.2 1.3.6.5 1.2Q12 13 12 21a1 1 0 0 1-1 1
    H6a1 1 0 0 1-1-1Q5.5 12 3 9c-.6-1 0-1.7 1-1q2 1.5 3.4 6C7 6 5 0 2.2 3.8c-.6.7-1.5 0-1-.8Z
    M5.9 17a1.1 1.1 0 1 0 2.2 0 1.1 1.1 0 1 0-2.2 0m3 0a1.1 1.1 0 1 0 2.2 0 1.1 1.1 0 1 0-2.2 0"/>
  <path d="M14.5 15c-.8-.7-.5-1.7.6-1.4q1 .3 2 2 .4-5 1.7-8.3c.4-.8 1.3-.5 1.2.4
    l-.5 8q1-2.5 2.5-3.5c.8-.5 1.5.2 1 1q-1.8 3-1.3 7.8a1 1 0 0 1-1 1h-4.5a1 1 0 0 1-1-1q.5-4.5-.7-6Z
    M16 18.5a1 1 0 1 0 2 0 1 1 0 1 0-2 0m2.8 0a1 1 0 1 0 2 0 1 1 0 1 0-2 0"/>
</g>`;

const alertStackIcon = `<g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
  <path d="M2 15V5a3 3 0 0 1 3-3h10"/>
  <rect x="6" y="6" width="16" height="16" rx="3"/>
  <path d="M14 10v4.5m0 3.5h.01"/>
</g>`;

const customIcons = { 'alert-stack': alertStackIcon, phpstan: phpstanIcon, testo: testoIcon, twig: twigIcon };

export function componentIcon(name) {
  const body = customIcons[name] ?? icons.icons[name].body;
  return `<svg class="component-icon" aria-hidden="true" width="16" height="16" viewBox="0 0 24 24">${body}</svg>`;
}

async function writePage(route, body) {
  const file = resolve(directory, '.' + route, 'index.md');
  await mkdir(dirname(file), { recursive: true });
  await writeFile(file, body);
}

function requirements({ require: required = {}, suggest = {} }, notes) {
  const entries = Object.entries(required);
  const properties = entries.map(([name, constraint]) => {
    const comment = notes[name]?.split(/\r\n|[\r\n]/).map(line => '        // ' + line) ?? [];
    return [...comment, `        ${JSON.stringify(name)}: ${JSON.stringify(constraint)}`].join('\n');
  });
  const blocks = [`    "require": {\n${properties.join(',\n')}\n    }`];
  const optional = Object.entries(suggest).filter(([name]) => name.startsWith('ext-'));
  if (optional.length) {
    const suggestions = optional.map(([name, reason]) => `        ${JSON.stringify(name)}: ${JSON.stringify(reason)}`);
    blocks.push(`    "suggest": {\n${suggestions.join(',\n')}\n    }`);
  }
  const sections = ['## Dependencies', '', '```jsonc composer-dependencies', '{', blocks.join(',\n'), '}', '```'];
  if (!entries.some(([name]) => name.startsWith('ext-'))) {
    sections.push('', 'This package declares no required PHP extensions.');
  }
  return sections.join('\n');
}

async function componentPages({ dir, title, icon, usedBy }, version, overview) {
  const root = version ? `.releases/${dir}/${version}` : `../packages/${dir}`;
  const readme = await readFile(resolve(root, 'README.md'), 'utf8');
  const [header, body] = readme.split('<!-- #endregion repository -->');
  if (!body?.trim() && !version) throw new Error('Missing guide in ' + root);
  const source = `@/../${root}`;
  const start = header.split('\n').length + 1;
  const sections = body?.trim() ? [
    '---\ntitleTemplate: false\n---',
    `<!--@include: ${source}/README.md#title-->`,
    ...(header.includes('<!-- #region description -->') ? [`<!--@include: ${source}/README.md#description-->`] : []),
    `<!--@include: ${source}/README.md#badges-->\n{.package-badges}`,
    `<!--@include: ${source}/README.md{${start},}-->`,
  ] : [`<!--@include: ${source}/README.md-->`];
  if (existsSync(resolve(root, 'docs/reference.md'))) {
    sections.push(`<!--@include: ${source}/docs/reference.md-->`);
  }
  const composer = resolve(root, 'composer.json');
  if (existsSync(composer)) {
    const purposes = version ? resolve(root, 'dependency-purposes.json') : resolve('dependencies', dir + '.json');
    const notes = version && !existsSync(purposes) ? {} : JSON.parse(await readFile(purposes, 'utf8'));
    sections.push(requirements(JSON.parse(await readFile(composer, 'utf8')), notes));
  }
  if (usedBy.length) {
    sections.push('## Used by');
    if (version) sections.push('Direct dependents in the current Thesis monorepo.');
    sections.push(usedBy.map(({ name, url }) => `[\`${name}\`](${url})`).join(', '));
  }
  sections.push('[Changelog](CHANGELOG.md)');
  await writePage(overview, sections.join('\n\n') + '\n');
  const item = { text: componentIcon(icon) + ' ' + title, link: overview };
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

export async function prepareGuides(groups, base) {
  await rm(directory, { recursive: true, force: true });
  await writePage('/project/contributing/', '<!--@include: @/../../CONTRIBUTING.md-->\n');
  await writePage('/project/security/', '<!--@include: @/../../SECURITY.md-->\n');
  const versions = JSON.parse(await readFile('.releases/versions.json', 'utf8'));
  const routes = {};
  const defaults = {};
  for (const pkg of Object.values(groups).flat()) {
    const root = '/' + pkg.dir + '/';
    const releases = Object.keys(versions[pkg.dir]);
    const defaultVersion = process.env.THESIS_DOCS_DEV === '1' ? 'dev' : releases[0] ?? 'dev';
    const choices = [...releases, 'dev'];
    defaults[pkg.dir] = root + defaultVersion + '/';
    for (const version of choices) {
      const overview = root + version + '/';
      const item = await componentPages(pkg, version === 'dev' ? null : version, overview);
      routes[overview] = { ref: versions[pkg.dir][version] ?? 'main', item };
      if (version !== defaultVersion) continue;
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
    '---', 'layout: page', 'title: Components', '---', '',
    '<main class="component-list">', '', '<header class="vp-doc">', '', '# Components', '', '</header>', '',
    ...Object.entries(groups).flatMap(([group, members]) => [
      '<section>', '',
      `## ${group}`, '',
      ...members.map(({ dir, title, description, icon }) =>
        `- [${componentIcon(icon).replaceAll('\n', '')} **${title}** <span>${description}</span>](${defaults[dir]})`),
      '', '</section>', '',
    ]),
    '</main>',
    '',
  ].join('\n'));
  await writePage('/guides/', [
    '---', 'layout: page', 'search: false', 'head:', '  - - meta',
    `    - { http-equiv: refresh, content: "0;url=..${sectionLinks.guides}" }`,
    '---', '', `[Continue](${sectionLinks.guides})`, '',
  ].join('\n'));
  await writePage('/', '---\nlayout: page\ntitle: Thesis — Structured concurrency for PHP\ntitleTemplate: false\n---\n\n<DocsHome />\n');
  return { defaults, guides, sectionLinks, versions, routes };
}
