import Beasties from 'beasties';
import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { defineConfig } from 'vitepress';
import { prepareGuides } from './guides.mjs';

const groups = JSON.parse(await readFile('catalog.json', 'utf8'));
const packages = Object.values(groups).flat();
const base = process.env.THESIS_DOCS_BASE || '/';
const { defaults, guides, sectionLinks, versions, routes } = await prepareGuides(groups, base);

export default defineConfig({
  base,
  title: 'Thesis',
  description: 'Thesis PHP component documentation',
  srcDir: '.generated',
  head: [['link', { rel: 'icon', href: base + 'mark.svg' }]],
  vite: { publicDir: resolve('public') },
  async buildEnd({ outDir }) {
    const home = resolve(outDir, 'index.html');
    const css = new Beasties({
      path: outDir,
      publicPath: base,
      preload: 'media',
      fonts: false,
      allowRules: [/\.dark\b/],
    });
    const html = await readFile(home, 'utf8');
    await writeFile(home, await css.process(html.replaceAll('rel="preload stylesheet"', 'rel="stylesheet"')));
  },
  themeConfig: {
    sectionLinks,
    versions: Object.fromEntries(Object.entries(versions).map(([dir, refs]) => [dir, Object.keys(refs)])),
    chapterPaths: Object.values(routes).flatMap(({ item }) => item.items?.slice(1).map(chapter => chapter.link) ?? []),
    logo: { light: '/thesis.svg', dark: '/thesis-dark.svg', alt: 'Thesis' },
    siteTitle: false,
    logoLink: '/',
    nav: [
      { text: 'Guides', link: sectionLinks.guides, activeMatch: '^/guides/' },
      { text: 'Components', link: sectionLinks.components, activeMatch: '^/(components|' + packages.map(pkg => pkg.dir).join('|') + ')/' },
      { text: 'Contributing', link: '/project/contributing/' },
      { text: 'Security', link: '/project/security/' },
    ],
    sidebar: {
      ...Object.fromEntries(Object.entries(routes).map(([path, { item }]) => {
        const dir = path.split('/')[1];
        return [path, Object.entries(groups).map(([text, members]) => ({
          text,
          items: members.map(pkg => pkg.dir === dir ? item : routes[defaults[pkg.dir]].item),
        }))];
      })),
      '/guides/': [{ text: 'Guides', items: guides }],
    },
    outline: { level: [2, 4] },
    search: { provider: 'local' },
    socialLinks: [
      { icon: 'github', link: 'https://github.com/thesis-php/thesis' },
      { icon: 'telegram', link: 'https://t.me/thesis_php' },
    ],
  },
  markdown: {
    languages: ['jsonc'],
    codeTransformers: [{
      name: 'composer-dependency-links',
      preprocess(source, options) {
        if (options.meta?.__raw?.trim() !== 'composer-dependencies') return;
        options.decorations = [];
        for (const match of source.matchAll(/^ +"([\w.-]+\/[\w.-]+)": /gm)) {
          const name = match[1];
          const dir = name.split('/')[1];
          const href = name === 'thesis/' + dir && Object.hasOwn(defaults, dir)
            ? base + dir + '/'
            : 'https://packagist.org/packages/' + name;
          const start = match.index + match[0].indexOf('"') + 1;
          options.decorations.push({ start, end: start + name.length, tagName: 'a', properties: { href }, alwaysWrap: true });
        }
      },
    }],
    config(md) {
      const renderCode = md.renderer.rules.code_inline;
      md.renderer.rules.code_inline = (tokens, index, options, env, renderer) => {
        if (tokens[index].content.length <= 24) {
          tokens[index].attrSet('class', 'short-code');
        }
        return renderCode(tokens, index, options, env, renderer);
      };

      const renderLink = md.renderer.rules.link_open;
      md.renderer.rules.link_open = (tokens, index, options, env, renderer) => {
        const token = tokens[index];
        const href = token.attrGet('href');
        const dir = env.relativePath?.split('/')[0];
        if (href?.startsWith('https://thesis-php.dev/')) {
          token.attrSet('href', href.slice('https://thesis-php.dev'.length));
        } else if (packages.some(pkg => pkg.dir === dir) && href && !/^(?:[a-z][a-z0-9+.-]*:|[\/#])/i.test(href)) {
          const [, segment] = env.relativePath.split('/');
          const root = '/' + dir + '/';
          const ref = routes[root + segment + '/'].ref;
          token.attrSet('href', new URL(href, 'https://github.com/thesis-php/thesis/blob/' + ref + '/packages/' + dir + '/').href);
        }
        return renderLink ? renderLink(tokens, index, options, env, renderer) : renderer.renderToken(tokens, index, options);
      };
    },
  },
});
