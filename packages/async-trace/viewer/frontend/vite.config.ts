import { readFileSync } from 'node:fs';
import { defineConfig } from 'vite';
import { svelte } from '@sveltejs/vite-plugin-svelte';

export default defineConfig({
  plugins: [
    svelte(),
    {
      name: 'standalone-trace-viewer',
      enforce: 'post',
      generateBundle(_, bundle) {
        const script = bundle['viewer.js'];
        const styles = bundle['viewer.css'];
        if (script?.type !== 'chunk' || styles?.type !== 'asset') {
          throw new Error('Missing viewer script or styles.');
        }

        const licenses = ['inter', 'jetbrains-mono'].map(font =>
          readFileSync(`node_modules/@fontsource-variable/${font}/LICENSE`, 'utf8')
        );
        const html = readFileSync('index.html', 'utf8')
          .replace('/* viewer styles */', () => `/*\n${licenses.join('\n')}\n*/\n${styles.source}`)
          .replace('/* viewer script */', () => script.code.replace(/<\/script/gi, '<\\/script'));

        delete bundle['viewer.js'];
        delete bundle['viewer.css'];
        this.emitFile({ type: 'asset', fileName: 'trace.html', source: html });
      },
    },
  ],
  build: {
    outDir: '../../resources',
    emptyOutDir: false,
    lib: { cssFileName: 'viewer', entry: 'src/main.ts', name: 'ThesisTrace', formats: ['iife'], fileName: () => 'viewer.js' },
  },
});
