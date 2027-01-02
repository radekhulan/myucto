<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ReleaseEntry } from '@/api/update'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import ReleaseNotes from '@/components/updates/ReleaseNotes.vue'

const props = withDefaults(defineProps<{
  releases: ReleaseEntry[]
  /** Kolik nejnovějších vydání je na začátku rozbalených. */
  expanded?: number
  /** Kolik nejnovějších vydání nese štítek Nové. */
  fresh?: number
}>(), { expanded: 1, fresh: 0 })

const { t, d } = useI18n()
const open = ref(new Set<string>())
// Doplněná starší vydání už otevřené položky nesmí zavřít, proto jen při změně nejnovějšího.
watch(() => props.releases[0]?.version, () => {
  open.value = new Set(props.releases.slice(0, Math.max(1, props.expanded)).map(r => r.version))
}, { immediate: true })
const allOpen = computed(() => props.releases.every(r => open.value.has(r.version)))

function toggle(version: string) {
  const next = new Set(open.value)
  if (!next.delete(version)) next.add(version)
  open.value = next
}
function toggleAll() {
  open.value = new Set(allOpen.value ? [] : props.releases.map(r => r.version))
}
</script>

<template>
  <div>
    <div v-if="releases.length > 1" class="mb-3 flex justify-end">
      <button type="button" :class="btnOutline('neutral')" data-test="release-toggle-all" @click="toggleAll">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.list" /></svg>
        {{ allOpen ? t('updates.collapse_all') : t('updates.expand_all') }}
      </button>
    </div>
    <ul class="divide-y divide-neutral-200 overflow-hidden rounded-lg border border-neutral-200 bg-surface">
      <li v-for="(release, index) in releases" :key="release.version" :data-release="release.version">
        <button type="button" class="flex w-full cursor-pointer items-start gap-3 px-4 py-3 text-left hover:bg-neutral-50" :aria-expanded="open.has(release.version)" @click="toggle(release.version)">
          <svg class="mt-0.5 h-4 w-4 shrink-0 text-neutral-400 transition-transform" :class="{ '-rotate-90': !open.has(release.version) }" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
          <span class="min-w-0 flex-1">
            <span class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
              <span class="font-semibold text-neutral-900">{{ t('updates.release_version', { version: release.version }) }}</span>
              <span v-if="release.published_at" class="text-xs text-neutral-500">{{ d(new Date(release.published_at), { day: 'numeric', month: 'numeric', year: 'numeric' }) }}</span>
              <span v-if="index < fresh" class="rounded-full bg-primary-100 px-1.5 py-0.5 text-[10px] font-semibold leading-none text-primary-700">{{ t('whats_new.badge') }}</span>
            </span>
            <span v-if="release.summary && !open.has(release.version)" class="mt-0.5 line-clamp-2 block text-sm text-neutral-600">{{ release.summary }}</span>
          </span>
        </button>
        <div v-if="open.has(release.version)" class="px-4 pb-4 pl-11">
          <ReleaseNotes v-if="release.notes_md" :markdown="release.notes_md" />
          <p v-else class="text-sm text-neutral-500">{{ t('updates.release_without_notes') }}</p>
          <a :href="release.url" target="_blank" rel="noopener" class="mt-3 inline-flex items-center gap-1 text-xs text-primary-600 hover:text-primary-800 hover:underline">
            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
            {{ t('updates.release_on_github') }}
          </a>
        </div>
      </li>
    </ul>
  </div>
</template>
