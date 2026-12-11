import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { globSync, readFileSync, statSync } from 'node:fs';
import { setTimeout } from 'node:timers/promises';

const inputs = [
  'docs/dependencies/*.json',
  'Makefile', 'compose.yaml', 'composer.json', 'composer.lock', 'monorepo.php',
  'docs/catalog.php', 'docs/releases.mjs', 'docs/package*.json', 'tools/monorepo/src/**/*.php',
  'packages/*/package.php', 'packages/*/composer.json', 'packages/*/README.md', 'packages/*/docs/reference.md',
  'packages/*/docs/chapters/*.md', 'docs/guides/*.md',
];
const nativeInputs = ['docs/.vitepress/*.mjs', 'docs/.vitepress/theme/**/*', 'docs/public/**/*', 'CONTRIBUTING.md', 'SECURITY.md'];

function snapshot(failed = false) {
  const files = [];
  for (const path of globSync(failed ? [...inputs, ...nativeInputs] : inputs).sort()) {
    try {
      const stat = statSync(path);
      if (!stat.isFile()) continue;
      let value = stat.mtimeMs;
      if (!failed && path.endsWith('.md')) {
        if (path.endsWith('/docs/reference.md')) value = null;
        else {
          const text = readFileSync(path, 'utf8');
          if (path.endsWith('/README.md')) {
            const [header, guide] = text.split('<!-- #endregion repository -->');
            value = guide?.trim() ? header.split('\n').length : null;
          } else value = text.match(/^# (.+)$/m)?.[1] ?? null;
        }
      }
      files.push([path, value]);
    } catch (error) {
      if (error.code !== 'ENOENT') throw error;
    }
  }
  return JSON.stringify(files);
}

let stopping = false;
let child;
function stopChild() {
  if (child?.pid && child.exitCode === null && child.signalCode === null) process.kill(-child.pid, 'SIGTERM');
}
for (const signal of ['SIGTERM', 'SIGINT']) {
  process.on(signal, () => { stopping = true; stopChild(); });
}
while (!stopping) {
  const previous = snapshot();
  child = spawn(process.argv[2] ?? 'make', ['docs-serve'], { detached: true, stdio: ['ignore', 'inherit', 'inherit'] });
  const closed = once(child, 'close');
  try {
    while (!stopping && previous === snapshot()) {
      if (child.exitCode !== null || child.signalCode !== null) {
        console.error('Documentation server stopped. Waiting for an input change.');
        const failed = snapshot(true);
        while (!stopping && failed === snapshot(true)) await setTimeout(500);
        break;
      }
      await setTimeout(500);
    }
  } finally {
    stopChild();
    await closed;
  }
}
