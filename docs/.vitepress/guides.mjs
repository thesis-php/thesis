import { mkdir, readFile, rm, symlink, writeFile } from 'node:fs/promises';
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

export async function prepareGuides(packages, base) {
  await rm(directory, { recursive: true, force: true });
  await writePage('/project/contributing/', '<!--@include: @/../../CONTRIBUTING.md-->\n');
  await writePage('/project/security/', '<!--@include: @/../../SECURITY.md-->\n');
  for (const { dir } of packages) {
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
    const assets = resolve('../packages', dir, 'assets');
    if (existsSync(assets)) {
      await symlink(assets, resolve(directory, dir, 'assets'), 'dir');
    }
  }
  if (packages.length === 1) {
    const url = '/' + packages[0].dir + '/';
    await writePage('/', '---\nlayout: page\nsearch: false\nhead:\n  - - meta\n    - http-equiv: refresh\n      content: "0; url=' + base + packages[0].dir + '/"\n---\n\n[' + 'thesis/' + packages[0].dir + '](' + url + ')\n');
  } else {
    await writePage('/', '# Packages\n\n' + packages.map(pkg =>
      '- [' + componentIcon(pkg.icon) + ' thesis/' + pkg.dir + '](/' + pkg.dir + '/) — ' + pkg.description).join('\n'));
  }
}
