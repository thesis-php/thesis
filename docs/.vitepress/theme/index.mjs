import DefaultTheme from 'vitepress/theme';
import Layout from './Layout.vue';

import DocsHome from './DocsHome.vue';

export default {
  extends: DefaultTheme,
  Layout,
  enhanceApp({ app }) {
    app.component('DocsHome', DocsHome);
  },
};
