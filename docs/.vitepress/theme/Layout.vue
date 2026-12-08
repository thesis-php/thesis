<script setup>
import { withBase } from 'vitepress';
import DefaultTheme from 'vitepress/theme';
</script>

<template>
  <DefaultTheme.Layout>
    <template #doc-after>
      <footer class="project-links">
        <a :href="withBase('/project/contributing/')">Contributing</a>
        <a :href="withBase('/project/security/')">Security</a>
        <a href="https://github.com/thesis-php/thesis/blob/main/LICENSE">MIT License</a>
      </footer>
    </template>
  </DefaultTheme.Layout>
</template>

<style scoped>
:global(.vp-doc :not(pre) > code) {
  display: inline-block;
  max-width: 100%;
  padding: 1px 4px;
  line-height: 1.35;
  overflow-wrap: anywhere;
}

:global(.vp-doc a > code) {
  text-decoration: underline;
  text-underline-offset: 0.15em;
}

:global(.component-icon) {
  display: inline-block;
  margin-right: 0.2em;
  vertical-align: -0.15em;
}

.project-links {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 8px 20px;
  margin-top: 24px;
  color: var(--vp-c-text-2);
  font-size: 13px;
  line-height: 24px;
}

:global(#app .VPDoc) {
  padding-bottom: 16px;
}

:global(#app .VPDoc .content) {
  padding-bottom: 0;
}

a:hover, a:focus-visible {
  color: var(--vp-c-brand-1);
  text-decoration: underline;
}
</style>
