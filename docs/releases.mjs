import { execFileSync } from 'node:child_process';
import { closeSync, mkdirSync, openSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';

const archive = 'docs/.releases';
const catalog = JSON.parse(readFileSync('docs/catalog.json', 'utf8'));
const versions = Object.fromEntries(Object.values(catalog).flat().map(({ dir }) => [dir, {}]));

function git(...args) {
  return execFileSync('git', args, { encoding: 'utf8' });
}

function exportSeries(name, series, tag) {
  const root = `packages/${name}/`;
  const purposes = `docs/dependencies/${name}.json`;
  const paths = git('ls-tree', '-rz', '--name-only', tag, '--', root + 'README.md', root + 'composer.json', root + 'docs', root + 'assets', purposes);
  for (const path of paths.split('\0').filter(Boolean)) {
    const target = `${archive}/${name}/${series}/${path === purposes ? 'dependency-purposes.json' : path.slice(root.length)}`;
    mkdirSync(dirname(target), { recursive: true });
    const file = openSync(target, 'w');
    try {
      execFileSync('git', ['show', tag + ':' + path], { stdio: ['ignore', file, 'inherit'] });
    } finally {
      closeSync(file);
    }
  }
}

rmSync(archive, { recursive: true, force: true });
mkdirSync(archive);
const tags = git('tag', '--list', '*/v*').trim().split('\n');
const byVersion = new Intl.Collator('en', { numeric: true });
tags.sort((a, b) => byVersion.compare(b, a));
const revisions = new Map();
for (const tag of tags) {
  const match = /^(.+\/v\d+\.\d+\.\d+)-docs-[1-9]\d*$/.exec(tag);
  if (match && !revisions.has(match[1])) revisions.set(match[1], tag);
}
for (const tag of tags) {
  const match = /^([^/]+)\/v(\d+\.\d+)\.\d+$/.exec(tag);
  if (!match || !Object.hasOwn(versions, match[1])) continue;
  const [, name, minor] = match;
  const series = minor + '.x';
  if (versions[name][series]) continue;
  const ref = revisions.get(tag) ?? tag;
  exportSeries(name, series, ref);
  versions[name][series] = ref;
}
writeFileSync(archive + '/versions.json', JSON.stringify(versions));
