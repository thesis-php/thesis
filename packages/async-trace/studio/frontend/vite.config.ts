import { readFileSync } from 'node:fs';
import { defineConfig } from 'vite';
import { svelte } from '@sveltejs/vite-plugin-svelte';

export default defineConfig({
  plugins: [
    svelte(),
    {
      name: 'standalone-trace-studio',
      enforce: 'post',
      generateBundle(_, bundle) {
        const script = bundle['studio.js'];
        const styles = bundle['studio.css'];
        if (script?.type !== 'chunk' || styles?.type !== 'asset') {
          throw new Error('Missing studio script or styles.');
        }

        const licenses = ['inter', 'jetbrains-mono'].map(font =>
          readFileSync(`node_modules/@fontsource-variable/${font}/LICENSE`, 'utf8')
        );
        licenses.push(readFileSync('node_modules/@lucide/svelte/LICENSE', 'utf8'));
        const html = readFileSync('index.html', 'utf8')
          .replace('/* studio styles */', () => `/*\n${licenses.join('\n')}\n*/\n${styles.source}`)
          .replace('/* studio script */', () => script.code.replace(/<\/script/gi, '<\\/script'));

        delete bundle['studio.js'];
        delete bundle['studio.css'];
        this.emitFile({ type: 'asset', fileName: 'trace.html', source: html });
      },
    },
  ],
  build: {
    outDir: '../../resources',
    emptyOutDir: false,
    lib: { cssFileName: 'studio', entry: 'src/main.ts', name: 'ThesisTrace', formats: ['iife'], fileName: () => 'studio.js' },
  },
});
