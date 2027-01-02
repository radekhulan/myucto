<script setup lang="ts">
import { computed } from 'vue'
import { renderMarkdown } from '@/utils/miniMarkdown'

const props = defineProps<{ markdown: string }>()
const html = computed(() => renderMarkdown(props.markdown))
</script>

<template>
  <!-- renderMarkdown vstup nejdřív celý escapuje, do výstupu se HTML z poznámek nedostane. -->
  <div class="release-notes max-w-none text-sm" v-html="html"></div>
</template>

<style scoped>
.release-notes :deep(> :first-child) { margin-top: 0; }
.release-notes { overflow-wrap: anywhere; }
.release-notes :deep(h1),
.release-notes :deep(h2),
.release-notes :deep(h3) {
  font-weight: 600;
  color: var(--color-neutral-900);
  margin: 1em 0 0.4em;
  line-height: 1.3;
}
.release-notes :deep(h1) { font-size: 1.25rem; }
.release-notes :deep(h2) { font-size: 1.1rem; }
.release-notes :deep(h3) { font-size: 1rem; }
.release-notes :deep(p) { margin: 0.4em 0; line-height: 1.55; color: var(--color-neutral-700); }
.release-notes :deep(ul),
.release-notes :deep(ol) {
  margin: 0.4em 0;
  padding-left: 1.5em;
  color: var(--color-neutral-700);
}
.release-notes :deep(ul) { list-style: disc; }
.release-notes :deep(ol) { list-style: decimal; }
.release-notes :deep(li) { margin: 0.15em 0; }
.release-notes :deep(code) {
  background: var(--color-neutral-100);
  color: var(--color-danger-600);
  padding: 0 4px;
  border-radius: 3px;
  font-size: 0.85em;
  font-family: var(--font-mono);
}
.release-notes :deep(pre) {
  background: #1e1e2e;
  color: #cdd6f4;
  padding: 0.75em 1em;
  border-radius: 6px;
  overflow-x: auto;
  margin: 0.6em 0;
  font-size: 0.85em;
  line-height: 1.5;
}
.release-notes :deep(pre code) { background: transparent; color: inherit; padding: 0; }
.release-notes :deep(strong) { font-weight: 600; color: var(--color-neutral-900); }
.release-notes :deep(em) { font-style: italic; }
.release-notes :deep(a) { color: var(--color-primary-600); text-decoration: underline; }
.release-notes :deep(a:hover) { color: var(--color-primary-700); }
</style>
