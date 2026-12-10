<script setup>
import { computed } from 'vue';
import { useData, useRouter, withBase } from 'vitepress';

const { page, theme } = useData();
const router = useRouter();
const component = computed(() => page.value.relativePath.split('/')[0]);
const version = computed(() => page.value.relativePath.split('/')[1]);
const choices = computed(() => {
  const releases = theme.value.versions[component.value];
  if (!releases) return [];
  return [...releases.filter(release => release.endsWith('.x') || release === version.value), 'dev'];
});

function switchVersion(event) {
  const target = '/' + component.value + '/' + event.target.value + '/';
  const segments = page.value.relativePath.split('/').slice(2, -1);
  const chapter = target + segments.join('/') + '/';
  router.go(withBase(theme.value.chapterPaths.includes(chapter) ? chapter : target));
}
</script>

<template>
  <div v-if="choices.includes(version)" class="version-picker">
    <span>Version</span>
    <span v-if="choices.length === 1">{{ version }}</span>
    <span v-else class="version-control">
      <span aria-hidden="true">{{ version }}</span>
      <select aria-label="Version" :value="version" @change="switchVersion">
        <option v-for="choice in choices" :key="choice" :value="choice" :selected="choice === version">{{ choice }}</option>
      </select>
    </span>
  </div>
</template>

<style scoped>
.version-picker {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 16px;
  padding-block: 6px 12px;
  padding-inline-end: 6px;
  border-bottom: 1px solid var(--vp-c-divider);
  font-size: 14px;
  font-weight: 600;
}

.version-control {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.version-picker:not(.inline-version) {
  line-height: 32px;
  padding-block: 2px 10px;
  margin-bottom: 10px;
}

.version-control::after {
  content: "";
  width: 6px;
  height: 6px;
  border: solid currentColor;
  border-width: 0 1.5px 1.5px 0;
  transform: translateY(-2px) rotate(45deg);
}

.version-control:has(select:focus-visible) {
  outline: 2px solid var(--vp-c-brand-1);
  outline-offset: 3px;
}

select {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  opacity: 0;
  cursor: pointer;
}
</style>
