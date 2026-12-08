import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { defineConfig } from 'vitepress';
import { componentIcon, prepareGuides } from './guides.mjs';

const packages = JSON.parse(await readFile('catalog.json', 'utf8'));
const base = process.env.THESIS_DOCS_BASE || '/';
await prepareGuides(packages, base);

export default defineConfig({
  base,
  title: 'Thesis',
  description: 'Thesis PHP component documentation',
  srcDir: '.generated',
  appearance: { initialValue: 'light' },
  head: [['link', { rel: 'icon', href: base + 'mark.svg' }]],
  vite: { publicDir: resolve('public') },
  themeConfig: {
    logo: { light: '/thesis.svg', dark: '/thesis-dark.svg', alt: 'Thesis' },
    siteTitle: false,
    logoLink: packages.length === 1 ? base + packages[0].dir + '/' : base,
    nav: [
      { text: 'Contributing', link: '/project/contributing/' },
      { text: 'Security', link: '/project/security/' },
    ],
    sidebar: [{
      text: 'Components',
      items: packages.map(({ dir, icon }) => ({ text: componentIcon(icon) + ' ' + dir, link: '/' + dir + '/' })),
    }],
    outline: { level: [2, 4] },
    search: { provider: 'local' },
    socialLinks: [
      { icon: 'github', link: 'https://github.com/thesis-php/thesis' },
      { icon: 'telegram', link: 'https://t.me/thesis_php' },
    ],
  },
  markdown: {
    config(md) {
      const renderLink = md.renderer.rules.link_open;
      md.renderer.rules.link_open = (tokens, index, options, env, renderer) => {
        const token = tokens[index];
        const href = token.attrGet('href');
        const dir = env.relativePath?.split('/')[0];
        if (dir && href && !/^(?:[a-z][a-z0-9+.-]*:|[\/#])/i.test(href)) {
          token.attrSet('href', new URL(href, 'https://github.com/thesis-php/thesis/blob/main/packages/' + dir + '/').href);
        }
        return renderLink ? renderLink(tokens, index, options, env, renderer) : renderer.renderToken(tokens, index, options);
      };
    },
  },
});
