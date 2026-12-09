<script setup>
import { useData, withBase } from 'vitepress';

const { theme, isDark } = useData();
// Start once the parent has cleared the left fade.
const animationStart = '-0.44s';
</script>

<template>
  <main class="landing">
    <header class="intro">
      <div class="identity">
        <h1 aria-label="Thesis">
          <svg viewBox="258 24 416 116" aria-hidden="true">
            <image :href="withBase(isDark ? '/thesis-dark.svg' : '/thesis.svg')" width="672" height="164"/>
          </svg>
        </h1>
        <p class="tagline">
          <strong>Structured concurrency for PHP.</strong>
          <span>Branch into tasks. <em>Rejoin automatically.</em></span>
        </p>
      </div>
      <div class="gallery">
        <svg class="herd" viewBox="0 0 440 228" role="img" aria-labelledby="herd-title">
          <title id="herd-title">A parent task waits for both child tasks to finish before continuing.</title>
          <defs>
            <symbol id="elephant" viewBox="0 0 219 164">
              <image :href="withBase('/mark.svg')" width="219" height="164" transform="translate(219) scale(-1 1)"/>
            </symbol>
            <linearGradient id="trail-fade" gradientUnits="userSpaceOnUse" x1="14" x2="416">
              <stop stop-color="white" stop-opacity="0"/>
              <stop offset=".03" stop-color="white"/>
              <stop offset=".97" stop-color="white"/>
              <stop offset="1" stop-color="white" stop-opacity="0"/>
            </linearGradient>
            <mask id="trail-window" maskUnits="userSpaceOnUse" x="14" y="0" width="402" height="228">
              <rect x="14" width="402" height="228" fill="url(#trail-fade)"/>
            </mask>
            <!-- The lower calf turns around its centre on a gentler curve inside the trail. -->
            <path id="lower-run" d="M100 99 C143 99 148 172 181 172 H278 C297 172 303 101 345 101"/>
          </defs>
          <text class="php-tag" x="14" y="126" dy="0.5ex" textLength="57" aria-hidden="true">&lt;?php</text>
          <g class="trails">
            <path d="M75 126 H416"/>
            <path id="upper-trail" d="M100 126 C133 126 125 43 162 43 H282 C319 43 312 126 345 126"/>
            <path id="lower-trail" d="M100 126 C133 126 125 197 162 197 H282 C319 197 312 126 345 126"/>
          </g>
          <g class="still">
            <use href="#elephant" x="26" y="58" width="78" height="59"/>
            <use href="#elephant" x="183" y="5" width="44" height="33"/>
            <use href="#elephant" x="227" y="156" width="44" height="33"/>
          </g>
          <g class="running">
            <g v-for="(trail, i) in ['upper-trail', 'lower-run']" :key="trail" opacity="0">
              <animateMotion rotate="auto" dur="4.911s" :begin="animationStart" repeatCount="indefinite" calcMode="linear"
                :keyTimes="i === 0 ? '0;0.125;0.65;1' : '0;0.085;0.85;1'" :keyPoints="i === 0 ? '0.18;0.18;0.82;0.82' : '0;0;1;1'">
                <mpath :href="'#' + trail"/>
              </animateMotion>
              <animate attributeName="opacity" values="0;0;1;1;0;0" dur="4.911s" :begin="animationStart" repeatCount="indefinite"
                :keyTimes="i === 0 ? '0;0.125;0.175;0.59;0.65;1' : '0;0.085;0.12;0.795;0.85;1'"/>
              <g>
                <animateTransform attributeName="transform" type="translate" values="0 0;0 -2;0 0"
                  dur="0.24s" :begin="animationStart" repeatCount="indefinite"/>
                <use href="#elephant" x="-22" :y="i === 0 ? -38 : -16.5" width="44" height="33"/>
              </g>
            </g>
            <g mask="url(#trail-window)">
              <g>
                <animateMotion id="parentRun" path="M14 126 H416" dur="4.911s" calcMode="linear" :begin="`${animationStart};parentRun.end`"
                  keyTimes="0;0.1501;0.5777;0.8587;1" keyPoints="0;0.21393;0.85075;0.85075;1"/>
                <g>
                  <animateTransform attributeName="transform" type="translate" values="0 0;0 -4;0 0"
                    begin="parentRun.begin" dur="0.3152s" repeatCount="9"/>
                  <animateTransform attributeName="transform" type="translate" values="0 0;0 -4;0 0"
                    begin="parentRun.begin+4.217s" dur="0.347s" repeatCount="2"/>
                  <!-- Copies one trail-width apart wrap the silhouette through both edges. -->
                  <use v-for="offset in [-402, 0, 402]" :key="offset" href="#elephant"
                    :x="offset - 39" :y="offset < 0 ? -68 : -63" width="78" height="59">
                    <animate v-if="offset === 0" attributeName="y" values="-68;-68;-63;-63"
                      keyTimes="0;0.13;0.18;1" dur="4.911s" begin="parentRun.begin"/>
                  </use>
                </g>
              </g>
            </g>
          </g>
          <circle class="junction" cx="100" cy="126" r="4"/>
          <circle class="junction" cx="345" cy="126" r="4"/>
        </svg>
      </div>
    </header>

    <nav aria-label="Documentation sections">
      <a :href="withBase(theme.sectionLinks.guides)">
        <span class="pages" aria-hidden="true"><i></i><i></i><i></i></span>
        <span class="arrow" aria-hidden="true">→</span>
        <h2>Guides</h2>
        <p>Learn structured concurrency, one example at a time.</p>
      </a>
      <a :href="withBase(theme.sectionLinks.components)">
        <span class="blocks" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
        <span class="arrow" aria-hidden="true">→</span>
        <h2>Components</h2>
        <p>Explore the packages and look up their APIs.</p>
      </a>
    </nav>
  </main>
</template>

<style scoped>
.landing {
  min-height: calc(100svh - var(--vp-nav-height) - var(--vp-layout-top-height, 0px));
  padding-block: clamp(28px, 5vw, 76px) 64px;
  padding-inline: max(clamp(20px, 4vw, 48px), calc((100% - 1044px) / 2));
  background-color: var(--vp-c-bg);
  background-image: radial-gradient(ellipse 85% 130% at 42% -25%, transparent 73%, #8b9dd623 84%, #79c9d33d 94%, transparent 110%);
}

.intro {
  position: relative;
  isolation: isolate;
  display: flex;
  align-items: center;
  overflow: hidden;
  padding: clamp(28px, 5vw, 68px);
  color: var(--vp-c-text-1);
}

h1, h2 {
  font-family: var(--vp-font-family-base);
  font-weight: 650;
  letter-spacing: -0.055em;
  line-height: 1;
}

.intro { justify-content: space-between; gap: clamp(24px, 5vw, 72px); }
.identity { flex: 1; min-width: 0; }
h1 svg { display: block; width: min(100%, 420px); }
.tagline { margin-top: clamp(18px, 2vw, 28px); }
.tagline strong {
  display: block;
  font-size: clamp(20px, 1.75vw, 26px);
  font-weight: 600;
  letter-spacing: -0.035em;
  line-height: 1.18;
  text-wrap: balance;
}
.tagline span {
  display: block;
  margin-top: 7px;
  color: var(--vp-c-text-2);
  font-size: clamp(16px, 1.25vw, 18px);
  line-height: 1.4;
}
.tagline em { color: var(--vp-c-brand-1); font-style: normal; font-weight: 550; }
.gallery { width: 53%; }
.herd { width: 100%; color: var(--vp-c-text-2); }
.running { display: none; }
@media (prefers-reduced-motion: no-preference) {
  .running { display: inline; }
  .still { display: none; }
}
.php-tag { fill: currentColor; font: 600 18px var(--vp-font-family-mono); }
.trails { fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; }
.trails, .php-tag { opacity: .45; }
.junction { fill: currentColor; }
nav {
  margin-top: 18px;
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 18px;
}

nav a {
  position: relative;
  padding: clamp(24px, 4vw, 44px);
  padding-bottom: 60px;
  border: 1px solid var(--vp-c-divider);
  border-radius: 16px;
  background: color-mix(in srgb, var(--vp-c-bg) 44%, transparent);
  color: var(--vp-c-text-1);
  text-decoration: none;
}

h2 { margin-top: 28px; font-size: clamp(32px, 4vw, 50px); }
nav p { margin-top: 10px; line-height: 1.5; }
nav a:is(:hover, :focus-visible) {
  border-color: color-mix(in srgb, var(--vp-c-brand-1) 55%, var(--vp-c-divider));
}
nav a:focus-visible { outline: 3px solid var(--vp-c-text-1); outline-offset: 3px; }
.arrow { position: absolute; bottom: 22px; right: 28px; font-size: 27px; }

@media (prefers-reduced-motion: no-preference) {
  nav a { transition: border-color 240ms ease-out; }
  .arrow { transition: transform 240ms ease-out; }
  nav a:is(:hover, :focus-visible) .arrow { transform: translateX(4px); }
}

.pages, .blocks { height: 44px; width: 52px; display: block; position: relative; }
.pages i { position: absolute; width: 34px; height: 38px; border: 2px solid; border-radius: 3px; background: var(--vp-c-bg-soft); }
.pages i:first-child { transform: rotate(-16deg); }
.pages i:nth-child(2) { transform: translateX(6px) rotate(-5deg); }
.pages i:last-child { transform: translateX(12px) rotate(7deg); }
.blocks { display: grid; grid-template-columns: repeat(2, 20px); gap: 3px; }
.blocks i { width: 20px; height: 20px; border: 2px solid; border-radius: 3px; }
.blocks i:last-child { background: currentColor; transform: translate(3px, -3px); }

@media (min-width: 651px) {
  .landing { padding-block: clamp(20px, 4vh, 44px); }
  .intro { padding-block: clamp(18px, 3vh, 36px); }
  .intro { padding-inline-end: clamp(20px, 2.5vw, 40px); }
  .herd { display: block; max-height: clamp(180px, 33vh, 280px); }
}

@media (min-width: 960px) and (min-height: 640px) {
  .landing {
    display: grid;
    grid-template-rows: repeat(2, 1fr);
    gap: 18px;
  }
  nav { margin-top: 0; }
  nav a { display: flex; flex-direction: column; justify-content: center; }
}

@media (max-width: 650px) {
  nav { grid-template-columns: 1fr; }
  .intro { flex-direction: column; align-items: flex-start; }
  .identity { width: 100%; }
  .gallery { width: min(100%, 420px); align-self: center; }
}
</style>
