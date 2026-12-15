<script setup lang="ts">
import { onMounted, onUnmounted, ref, watchEffect } from 'vue'
import { useI18n } from 'vue-i18n'
import AppBrand from '@/components/layout/AppBrand.vue'
import { btnOutline } from '@/components/ui/buttonStyles'

const props = defineProps<{ title: string }>()
const { t } = useI18n()
const fullscreenEnabled = document.fullscreenEnabled
const fullscreen = ref(Boolean(document.fullscreenElement))
const error = ref('')

function syncFullscreen() { fullscreen.value = Boolean(document.fullscreenElement) }

async function toggleFullscreen() {
  error.value = ''
  try {
    if (fullscreen.value) await document.exitFullscreen()
    else if (fullscreenEnabled) await document.documentElement.requestFullscreen()
  } catch {
    error.value = t('pos.fullscreen_unavailable')
  }
}

watchEffect(() => { document.title = props.title })
onMounted(() => document.addEventListener('fullscreenchange', syncFullscreen))
onUnmounted(() => document.removeEventListener('fullscreenchange', syncFullscreen))
</script>

<template>
  <div class="pos-display-shell flex flex-col bg-neutral-100 text-neutral-800">
    <header class="shrink-0 border-b border-neutral-200 bg-surface">
      <div class="mx-auto flex max-w-6xl items-center justify-between gap-2 px-4 py-2 sm:px-7">
        <div class="flex min-w-0 items-center gap-3">
          <AppBrand text-class="hidden" />
          <h1 class="min-w-0 truncate text-lg font-bold">{{ title }}</h1>
        </div>
        <button v-if="fullscreenEnabled" type="button" :class="[btnOutline('neutral'), 'min-h-11 shrink-0']"
          :aria-label="t(fullscreen ? 'pos.exit_fullscreen' : 'pos.fullscreen')"
          :title="t(fullscreen ? 'pos.exit_fullscreen' : 'pos.fullscreen')" @click="toggleFullscreen">
          <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="fullscreen ? 'M9 3v6H3m12-6v6h6M3 15h6v6m12-6h-6v6' : 'M3 9V3h6m6 0h6v6M3 15v6h6m6 0h6v-6'" />
          </svg>
          <span class="max-[380px]:sr-only">{{ t(fullscreen ? 'pos.exit_fullscreen' : 'pos.fullscreen') }}</span>
        </button>
      </div>
    </header>
    <main class="mx-auto flex min-h-0 w-full max-w-6xl flex-1 flex-col gap-3 p-3 sm:p-6">
      <p v-if="error" role="alert" class="rounded-md bg-danger-50 p-2 text-sm text-danger-700">{{ error }}</p>
      <slot />
    </main>
  </div>
</template>

<style scoped>
:global(html:has(.pos-display-shell)) { scrollbar-gutter: auto; overflow: hidden; }
:global(#app:has(.pos-display-shell)) { min-height: 100dvh; }

.pos-display-shell {
  height: 100dvh;
  overflow: hidden;
  padding: env(safe-area-inset-top) env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left);
}
</style>
