import { defineConfig } from 'vite';
import { svelte } from '@sveltejs/vite-plugin-svelte';

export default defineConfig({
  plugins: [svelte()],
  build: {
    lib: { cssFileName: 'fonts', entry: 'src/main.ts', name: 'ThesisTrace', formats: ['iife'], fileName: () => 'viewer.js' },
  },
});
