import { mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
const directory = resolve('.generated');

async function writePage(route, body) {
  const file = resolve(directory, '.' + route, 'index.md');
  await mkdir(dirname(file), { recursive: true });
  await writeFile(file, body);
}

export async function prepareGuides(packages, base) {
  await rm(directory, { recursive: true, force: true });
  for (const { dir } of packages) {
    const readme = await readFile('../packages/' + dir + '/README.md', 'utf8');
    const [header, body] = readme.split('<!-- head:end -->');
    if (!body?.trim()) throw new Error('Missing guide in packages/' + dir + '/README.md');
    // A Markdown include lets VitePress watch the source README while skipping its generated header.
    const start = header.split('\n').length + 1;
    await writePage('/' + dir + '/', `# thesis/${dir}\n\n<!--@include: @/../../packages/${dir}/README.md{${start},}-->\n`);
  }
  if (packages.length === 1) {
    const url = '/' + packages[0].dir + '/';
    await writePage('/', '---\nlayout: page\nsearch: false\nhead:\n  - - meta\n    - http-equiv: refresh\n      content: "0; url=' + base + packages[0].dir + '/"\n---\n\n[' + 'thesis/' + packages[0].dir + '](' + url + ')\n');
  } else {
    await writePage('/', '# Packages\n\n' + packages.map(pkg =>
      '- [thesis/' + pkg.dir + '](/' + pkg.dir + '/) — ' + pkg.description).join('\n'));
  }
}
