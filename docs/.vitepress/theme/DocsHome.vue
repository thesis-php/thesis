<script setup>
import { useData, withBase } from 'vitepress';

const { theme } = useData();
</script>

<template>
  <main class="landing">
    <header class="intro">
      <div>
        <h1>Thesis</h1>
        <p>Build asynchronous applications in PHP.</p>
      </div>
      <div class="orbit" aria-hidden="true">
        <img :src="withBase('/mark.svg')" alt="">
      </div>
    </header>

    <nav aria-label="Documentation sections">
      <a :href="withBase(theme.sectionLinks.guides)">
        <span class="pages" aria-hidden="true"><i></i><i></i><i></i></span>
        <span class="arrow" aria-hidden="true">↗</span>
        <h2>Guides</h2>
        <p>Learn structured concurrency, one example at a time.</p>
      </a>
      <a :href="withBase(theme.sectionLinks.components)">
        <span class="blocks" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
        <span class="arrow" aria-hidden="true">↗</span>
        <h2>Components</h2>
        <p>Explore the packages and look up their APIs.</p>
      </a>
    </nav>
  </main>
</template>

<style scoped>
.landing {
  max-width: 1140px;
  margin: auto;
  padding: clamp(28px, 5vw, 76px) clamp(20px, 4vw, 48px) 64px;
}

.intro {
  position: relative;
  isolation: isolate;
  display: flex;
  align-items: center;
  overflow: hidden;
  padding: clamp(28px, 5vw, 68px);
  border-radius: 20px;
  background: var(--vp-c-bg-soft);
  color: var(--vp-c-text-1);
}

h1, h2 {
  font-family: var(--vp-font-family-base);
  font-weight: 650;
  letter-spacing: -0.055em;
  line-height: 1;
}

h1 { font-size: clamp(42px, 6.4vw, 86px); }
.intro p { margin-top: 16px; color: var(--vp-c-text-2); }

.orbit {
  position: absolute;
  z-index: -1;
  inset: 0 0 0 auto;
  width: 36%;
  display: grid;
  place-items: center;
  background: repeating-radial-gradient(circle at 64% 48%, transparent 0 34px, var(--vp-c-divider) 35px 36px);
  mask-image: linear-gradient(to right, transparent, black 16%);
}

.orbit img { width: min(52%, 156px); transform: rotate(-9deg); }

nav {
  margin-top: 18px;
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 18px;
}

nav a {
  position: relative;
  padding: clamp(24px, 4vw, 44px);
  border: 1px solid var(--vp-c-divider);
  border-radius: 16px;
  background: var(--vp-c-bg);
  color: var(--vp-c-text-1);
  text-decoration: none;
}

h2 { margin-top: 28px; font-size: clamp(32px, 4vw, 50px); }
nav p { margin-top: 10px; line-height: 1.5; }
nav a:is(:hover, :focus-visible) h2 { text-decoration: underline; text-underline-offset: 5px; }
nav a:focus-visible { outline: 3px solid var(--vp-c-text-1); outline-offset: 3px; }
.arrow { position: absolute; top: 22px; right: 28px; font-size: 27px; }

.pages, .blocks { height: 44px; width: 52px; display: block; position: relative; }
.pages i { position: absolute; width: 34px; height: 38px; border: 2px solid; border-radius: 3px; background: var(--vp-c-bg-soft); }
.pages i:first-child { transform: rotate(-16deg); }
.pages i:nth-child(2) { transform: translateX(6px) rotate(-5deg); }
.pages i:last-child { transform: translateX(12px) rotate(7deg); }
.blocks { display: grid; grid-template-columns: repeat(2, 20px); gap: 3px; }
.blocks i { width: 20px; height: 20px; border: 2px solid; border-radius: 3px; }
.blocks i:last-child { background: currentColor; transform: translate(3px, -3px); }

@media (max-width: 650px) {
  nav { grid-template-columns: 1fr; }
  .orbit { width: 40%; opacity: 0.28; }
  .orbit img { display: none; }
}
</style>
