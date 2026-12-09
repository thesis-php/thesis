<script setup>
import { useData, withBase } from 'vitepress';

const { theme } = useData();
// Start once the parent has cleared the left fade.
const animationStart = '-0.44s';
</script>

<template>
  <main class="landing">
    <header class="intro">
      <div class="identity">
        <h1 aria-label="Thesis">
          <svg viewBox="258 24 416 116" aria-hidden="true">
            <path d="M637.8 135.673C620.601 135.673 609.134 129.52 605.568 120.711C605.079 119.382 604.799 118.054 604.799 116.935C604.799 112.251 608.295 109.104 613.05 109.104C616.336 109.104 619.132 110.573 621.929 113.719C625.914 118.963 630.529 121.34 638.29 121.34C645.701 121.34 650.525 118.263 650.525 113.299C650.525 109.244 647.938 107.077 640.597 105.469L628.012 102.812C613.329 99.6655 605.918 92.1844 605.918 81.0676C605.918 66.7346 618.293 57.5056 637.73 57.5056C653.252 57.5056 664.649 64.5672 667.096 73.0271C667.375 74.0759 667.585 75.0547 667.585 76.0336C667.585 80.1587 664.998 83.0253 659.754 83.0253C657.098 83.0253 654.161 82.0464 652.343 79.879C648.777 75.3344 644.722 71.8386 637.381 71.8386C630.459 71.8386 625.635 75.1247 625.635 79.9489C625.635 83.8643 628.571 86.4512 636.052 88.0593L648.428 90.7161C664.369 94.0722 670.941 99.9452 670.941 111.132C670.941 126.024 657.587 135.673 637.8 135.673Z"/>
            <path d="M586.269 49.8149C580.116 49.8149 575.362 45.1305 575.362 39.2574C575.362 33.3145 580.116 28.7 586.269 28.7C592.421 28.7 597.176 33.3145 597.176 39.2574C597.176 45.1305 592.421 49.8149 586.269 49.8149ZM586.269 135.533C579.906 135.533 576.061 131.548 576.061 124.906V68.273C576.061 61.6309 579.906 57.5757 586.269 57.5757C592.561 57.5757 596.477 61.6309 596.477 68.273V124.906C596.477 131.548 592.561 135.533 586.269 135.533Z"/>
            <path d="M535.296 135.673C518.097 135.673 506.63 129.52 503.064 120.711C502.575 119.382 502.295 118.054 502.295 116.935C502.295 112.251 505.791 109.104 510.546 109.104C513.832 109.104 516.628 110.573 519.425 113.719C523.41 118.963 528.025 121.34 535.786 121.34C543.197 121.34 548.021 118.263 548.021 113.299C548.021 109.244 545.434 107.077 538.093 105.469L525.508 102.812C510.825 99.6655 503.414 92.1844 503.414 81.0676C503.414 66.7346 515.789 57.5056 535.226 57.5056C550.748 57.5056 562.145 64.5672 564.592 73.0271C564.871 74.0759 565.081 75.0547 565.081 76.0336C565.081 80.1587 562.494 83.0253 557.25 83.0253C554.593 83.0253 551.657 82.0464 549.839 79.879C546.273 75.3344 542.218 71.8386 534.877 71.8386C527.955 71.8386 523.131 75.1247 523.131 79.9489C523.131 83.8643 526.067 86.4512 533.548 88.0593L545.924 90.7161C561.865 94.0722 568.437 99.9452 568.437 111.132C568.437 126.024 555.083 135.673 535.296 135.673Z"/>
            <path d="M462.509 135.673C439.087 135.673 425.313 121.2 425.313 96.9387C425.313 72.8174 439.367 57.5056 461.53 57.5056C482.785 57.5056 497.048 72.0483 497.048 92.3941C497.048 98.0574 493.832 101.274 488.169 101.274H445.38V102.183C445.38 113.299 452.092 120.571 462.439 120.571C469.921 120.571 474.815 118.054 480.338 111.551C482.506 109.314 484.323 108.545 486.98 108.545C491.385 108.545 494.951 111.342 494.951 116.026C494.951 117.634 494.462 119.312 493.553 120.99C488.588 130.219 476.982 135.673 462.509 135.673ZM445.589 88.7585H477.402C476.982 78.9701 470.69 72.6076 461.74 72.6076C452.791 72.6076 446.288 79.1798 445.589 88.7585Z"/>
            <path d="M357.84 135.532C351.897 135.532 347.633 131.897 347.633 124.905V42.1234C347.633 35.5512 351.408 31.6358 357.701 31.6358C363.993 31.6358 367.699 35.5512 367.699 42.1234V72.4673H368.118C372.104 63.0286 380.284 57.7149 391.68 57.7149C408.321 57.7149 417.829 68.4821 417.829 85.8215V124.905C417.829 131.897 413.634 135.532 407.622 135.532C401.679 135.532 397.414 131.897 397.414 124.905V90.1563C397.414 80.5078 392.659 74.6348 383.36 74.6348C373.712 74.6348 368.048 81.4167 368.048 91.275V124.905C368.048 131.897 363.853 135.532 357.84 135.532Z"/>
            <path d="M300.295 135.393C293.653 135.393 289.737 131.338 289.737 124.416V50.6536H268.902C263.169 50.6536 259.323 47.3675 259.323 41.914C259.323 36.4604 263.099 33.1743 268.902 33.1743H331.758C337.491 33.1743 341.266 36.4604 341.266 41.914C341.266 47.3675 337.421 50.6536 331.758 50.6536H310.852V124.416C310.852 131.338 306.937 135.393 300.295 135.393Z"/>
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
              <g fill="#416ad7" transform="translate(219) scale(-1 1)">
                <path d="M105.029 124.458C114.255 136.684 127.105 145.441 142.229 148.417C138.367 157.268 132.877 162.942 126.212 163.868C113.639 165.612 100.486 149.968 92.5694 126.231C96.8661 126.155 101.04 125.543 105.029 124.458Z"/>
                <path d="M213.679 109.297C207.201 142.151 190.963 165.999 175.595 163.866C169.119 162.967 163.751 157.587 159.91 149.166C181.083 146.827 200.163 133.022 211.761 112.82C212.425 111.666 213.065 110.491 213.679 109.297Z"/>
                <path fill-rule="evenodd" d="M114.571 21.4357C128.382 5.9004 147.639 -2.38032 167.265 0.602315C198.675 5.37773 220.759 37.6241 218.002 74.8182C217.84 76.9711 217.595 79.1411 217.263 81.3227C211.199 121.217 178.792 148.655 145.556 143.603C130.251 141.277 117.222 132.488 108.153 119.757C107.317 118.583 105.688 118.31 104.514 119.146C104.459 119.186 104.406 119.228 104.354 119.271C100.589 120.359 96.6308 120.978 92.5446 121.056C92.253 121.061 91.9591 121.065 91.6663 121.065C91.2383 121.065 90.8103 121.059 90.3851 121.047C89.1219 121.012 87.87 120.921 86.6336 120.785C77.2885 134.861 60.5757 143.088 44.5415 142.1C39.217 141.94 34.1249 140.763 29.4253 138.789C12.1707 131.909 3.80079e-05 115.273 0 95.838C0 88.6513 1.66415 81.8466 4.63407 75.7764C6.03716 72.9086 9.59845 72.0616 12.3821 73.625C15.0914 75.1468 16.1671 78.4686 15.4284 81.4869C14.6934 84.49 14.2859 87.8051 14.2859 91.2897C14.2859 104.863 20.4701 115.867 28.0991 115.867C35.7281 115.867 41.913 104.863 41.913 91.2897C41.913 91.0304 41.9094 90.7721 41.905 90.5148V73.0491H41.9144C41.9091 72.7379 41.905 72.425 41.905 72.1125C41.9054 50.8735 54.3104 32.6345 72.0244 24.7437C72.1666 24.7089 72.3102 24.6644 72.449 24.6039C73.9176 23.9633 75.4239 23.3949 76.9609 22.9018C81.5725 21.4224 86.4751 20.6244 91.5585 20.6244C96.7862 20.6245 101.82 21.4719 106.545 23.0336C104.114 26.2749 101.899 29.7417 99.9268 33.4026C99.244 34.6711 99.7176 36.2538 100.986 36.9371C102.254 37.6203 103.837 37.145 104.52 35.8767C107.38 30.5683 110.766 25.7265 114.571 21.4357ZM189.072 43.6165C187.813 43.6169 186.778 44.5823 186.509 45.8124C184.712 54.0426 177.381 60.2038 168.612 60.2038H147.035C138.266 60.2037 130.935 54.0425 129.138 45.8124C128.869 44.5821 127.834 43.6166 126.574 43.6165C125.227 43.617 124.134 44.7105 124.134 46.0578V98.1679C124.135 99.515 125.227 100.607 126.574 100.608C127.833 100.608 128.869 99.6433 129.138 98.4133C130.935 90.1829 138.265 84.0198 147.035 84.0197H168.612C177.381 84.0197 184.712 90.1829 186.509 98.4133C186.778 99.6431 187.814 100.607 189.072 100.608C190.419 100.607 191.512 99.515 191.512 98.1679V46.0578C191.512 44.7104 190.42 43.6168 189.072 43.6165ZM82.9527 72.1693C78.6661 72.1698 75.1898 75.645 75.1896 79.9317C75.1903 84.2179 78.6664 87.6928 82.9527 87.6933C87.239 87.6928 90.7136 84.2179 90.7143 79.9317C90.7142 75.6449 87.2394 72.1698 82.9527 72.1693Z"/>
                <path d="M129.225 0C130.931 5.91657e-05 132.621 0.093631 134.288 0.274574C125.178 4.43221 116.888 10.77 109.988 18.7592C104.863 16.8561 99.3818 15.7206 93.6793 15.4941C103.269 5.83031 115.675 7.57532e-05 129.225 0Z"/>
              </g>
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
h1 svg { display: block; width: min(100%, 420px); fill: #11212c; }
:global(html.dark .identity h1 svg) { fill: white; }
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
