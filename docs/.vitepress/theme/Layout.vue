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

  :global(.aside-content > .VPDocAside) {
    flex-grow: 0;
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

:global(#app) {
  --page-gutter: 24px;
}

:global(.VPSidebar .group > .VPSidebarItem.level-0) {
  padding-bottom: 10px;
}

@media (min-width: 768px) {
  :global(#app) {
    --page-gutter: 32px;
  }

  :global(.VPNavBar .VPNavBarMenu) {
    order: -1;
    margin-inline: 16px auto;
  }

  :global(.VPNavBar .VPNavBarSearch) {
    flex-grow: 0;
  }
}

@media (min-width: 960px) {
  :global(#app) {
    --vp-sidebar-width: 232px;
    --doc-column-top-gap: 24px;
    --layout-edge: max(0px, calc((100% - var(--vp-layout-max-width)) / 2));
    --page-start: calc(var(--layout-edge) + var(--vp-sidebar-width) + var(--page-gutter));
    --page-end: calc(var(--layout-edge) + var(--page-gutter));
  }

  :global(#app .VPContent.has-sidebar) {
    padding-inline: 0;
  }

  :global(#app .VPDoc) {
    max-width: none;
    padding-inline: var(--page-start) var(--page-end);
  }

  :global(#app .VPDoc > .container) {
    justify-content: flex-start;
    max-width: none;
  }

  :global(#app .VPDoc > .container > .content) {
    max-width: 688px;
    margin-inline: 0;
    padding-inline: 0;
  }

  :global(#app .VPSidebar .group:first-of-type),
  :global(#app .VPDoc) {
    padding-top: var(--doc-column-top-gap);
  }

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

  :global(.VPSidebar .VPSidebarItem .text) {
    padding-block: 3px;
    line-height: 20px;
  }

  :global(.VPSidebar .VPSidebarItem .caret) {
    height: 26px;
  }

  :global(.VPSidebar .group + .group) {
    padding-top: 6px;
  }

  :global(.VPSidebar .group > .VPSidebarItem.level-0) {
    padding-bottom: 6px;
  }
}

@media (min-width: 1280px) {
  :global(#app .VPDoc > .container) {
    --outline-width: calc(var(--vp-sidebar-width) - var(--page-gutter));
    display: grid;
    grid-template-columns: minmax(0, 1fr) var(--outline-width);
    column-gap: var(--page-gutter);
  }

  :global(#app .VPDoc > .container > .content) {
    grid-column: 1;
    justify-self: center;
    max-width: 800px;
  }

  :global(#app .VPDoc .content-container) {
    max-width: 100%;
  }

  :global(.VPDoc > .container > .aside) {
    grid-column: 2;
    padding-inline: 0;
  }

  :global(.VPDoc .aside-container),
  :global(.VPDoc .aside-curtain) {
    width: var(--outline-width);
  }

  :global(.VPDoc .aside-container) {
    padding-top: calc(var(--vp-nav-height) + var(--vp-layout-top-height, 0px) + var(--vp-doc-top-height, 0px) + var(--doc-column-top-gap));
  }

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

:global(.vp-doc .package-badges) {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  padding-block-end: calc((1lh - 1em) / 2);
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
  vertical-align: -0.22em;
}

:global(#app .VPSidebarItem.level-0 > .item > .text) {
  color: color-mix(in srgb, var(--vp-c-text-2) 70%, var(--vp-c-text-3));
  font-size: 12px;
  font-weight: 500;
}

/* The scrollbar can leave less than VitePress's 320px minimum. */
:global(body:has(.component-list)) {
  min-width: 0;
}

:global(.component-list) {
  max-width: 1108px;
  margin: 0 auto;
  padding: clamp(16px, 2vw, 24px) var(--page-gutter) 48px;
}

:global(.component-list header) {
  margin-bottom: 24px;
}

:global(.component-list section) {
  border-top: 1px solid var(--vp-c-divider);
  padding-block: 10px;
}

:global(.component-list h2) {
  padding-block: 5px;
  font-size: 15px;
  font-weight: 600;
}

:global(.component-list li > a) {
  display: grid;
  grid-template-columns: 18px 1fr;
  gap: 2px 10px;
  padding-block: 5px;
}

:global(.component-list .component-icon) {
  width: 18px;
  height: 18px;
  margin: 3px 0 0;
  color: var(--vp-c-brand-1);
}

:global(.component-list a span) {
  grid-column: 2;
  color: var(--vp-c-text-2);
  font-size: 14px;
  line-height: 1.5;
}

:global(.component-list a:is(:hover, :focus-visible) strong) {
  color: var(--vp-c-brand-1);
}

:global(.component-list li > a:focus-visible) {
  outline: 2px solid var(--vp-c-brand-1);
  outline-offset: 2px;
}

@media (min-width: 640px) {
  :global(.component-list li > a) {
    grid-template-columns: 18px 164px 1fr;
  }

  :global(.component-list a span) {
    grid-column: 3;
    line-height: 24px;
  }
}

@media (min-width: 840px) {
  :global(.component-list section) {
    display: grid;
    grid-template-columns: 14% 1fr;
  }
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
