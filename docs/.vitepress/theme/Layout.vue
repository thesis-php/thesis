<script setup>
import { withBase } from 'vitepress';
import VersionPicker from './VersionPicker.vue';
import DefaultTheme from 'vitepress/theme';
</script>

<template>
  <DefaultTheme.Layout>
    <template #aside-outline-before><VersionPicker /></template>
    <template #doc-before><VersionPicker class="inline-version" /></template>
    <template #doc-after>
      <footer class="project-links">
        <a :href="withBase('/project/contributing/')">Contributing</a>
        <a :href="withBase('/project/security/')">Security</a>
        <a href="https://github.com/thesis-php/thesis/blob/main/LICENSE" target="_blank" rel="noopener noreferrer">MIT License</a>
      </footer>
    </template>
  </DefaultTheme.Layout>
</template>

<style scoped>
@media (min-width: 1280px) {
  .version-picker.inline-version { display: none; }

  :global(.VPDocAside) {
    border-inline-start: 1px solid var(--vp-c-divider);
    padding-inline-start: 16px;
  }

  :global(.VPDocAside .VPDocAsideOutline .content) {
    border-left: 0;
    padding-left: 0;
  }

  :global(.VPDocAside .outline-marker) {
    left: -17px;
  }
}

:global(html) {
  scrollbar-gutter: stable;
}

@media (min-width: 768px) {
  :global(.VPNavBar .VPNavBarMenu) {
    order: -1;
    margin-inline: 16px auto;
  }

  :global(.VPNavBar .VPNavBarSearch) {
    flex-grow: 0;
  }
}

@media (min-width: 960px) {
  :global(#app .VPNavBar) {
    background-color: var(--vp-nav-bg-color);
  }

  :global(#app .VPNavBar.has-sidebar .wrapper) {
    padding-inline: 32px;
  }

  :global(#app .VPNavBar.has-sidebar .container) {
    max-width: calc(var(--vp-layout-max-width) - 64px);
  }

  :global(#app .VPNavBar.has-sidebar .container > .title) {
    position: static;
    width: auto;
    padding: 0;
  }

  :global(#app .VPNavBar.has-sidebar .content),
  :global(#app .VPNavBar.has-sidebar .divider) {
    padding: 0;
  }

  :global(#app .VPNavBarTitle.has-sidebar .title) {
    border-bottom-color: transparent;
  }

  :global(#app .VPNavBar .divider-line) {
    background-color: var(--vp-c-divider);
  }

  :global(#app .VPSidebar) {
    top: calc(var(--vp-layout-top-height, 0px) + var(--vp-nav-height));
    padding-top: 0;
    background-color: var(--vp-c-bg);
    border-inline-end: 1px solid var(--vp-c-divider);
  }

  :global(#app .VPSidebar .curtain) {
    display: none;
  }
}

@media (min-width: 1280px) {
  :global(.VPNavBar .content-body > .social-links) {
    margin-right: 0;
  }

  :global(.VPNavBar .content-body > .appearance) {
    order: 1;
  }

  :global(.VPNavBar .content-body > .social-links::before),
  :global(.VPNavBar .content-body > .appearance::before) {
    content: "";
    width: 1px;
    height: 24px;
    margin: 0 12px;
    background: var(--vp-c-divider);
  }
}

:global(.vp-doc h2) {
  margin-top: 24px;
}

:global(.vp-doc :not(pre) > code) {
  padding: 1px 4px;
  line-height: 1.35;
  overflow-wrap: anywhere;
}

:global(.vp-doc code.short-code) {
  white-space: nowrap;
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
  margin-top: auto;
  padding-top: 24px;
  color: var(--vp-c-text-2);
  font-size: 13px;
  line-height: 24px;
}

:global(.VPContent:has(> .VPDoc)),
:global(#app .VPDoc) {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
}

:global(#app .VPDoc) {
  padding-bottom: 16px;
}

:global(.VPDoc > .container) {
  display: flex;
}

:global(#app .VPDoc > .container > .content) {
  display: flex;
  min-width: 0;
  padding-bottom: 0;
}

:global(.VPDoc .content > .content-container) {
  display: flex;
  flex-direction: column;
  width: 100%;
}

a:hover, a:focus-visible {
  color: var(--vp-c-brand-1);
  text-decoration: underline;
}
</style>
