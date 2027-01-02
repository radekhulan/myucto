<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ReleaseEntry } from '@/api/update'
import { whatsNewApi } from '@/api/whatsNew'
import { btnOutline } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import ReleaseList from '@/components/updates/ReleaseList.vue'
import { useAuthStore } from '@/stores/auth'
import { apiErrorMessage } from '@/api/errors'

const PAGE = 20
const { t } = useI18n()
const auth = useAuthStore()
const releases = ref<ReleaseEntry[]>([])
const current = ref('')
const unseen = ref(0)
const total = ref(0)
const loading = ref(true)
const error = ref('')

async function load(append = false) {
  loading.value = true
  error.value = ''
  try {
    const data = await whatsNewApi.get(PAGE, append ? releases.value.length : 0)
    releases.value = append ? [...releases.value, ...data.releases] : data.releases
    total.value = data.total
    current.value = data.current
    if (!append) {
      unseen.value = data.unseen_count
      if (data.unseen_count > 0 && !auth.isDemo) void whatsNewApi.markSeen().catch(() => {})
    }
  } catch (e) {
    error.value = apiErrorMessage(e, t('whats_new.load_failed'))
  } finally {
    loading.value = false
  }
}
onMounted(() => load())
</script>

<template>
  <div class="mx-auto max-w-4xl">
    <header class="mb-5">
      <h1 class="text-2xl font-semibold text-neutral-900">{{ t('whats_new.title') }}</h1>
      <p v-if="current" class="mt-0.5 text-sm text-neutral-500">
        {{ unseen > 0 ? t('whats_new.subtitle_unseen', { version: current, count: unseen }) : t('whats_new.subtitle', { version: current }) }}
      </p>
    </header>
    <div v-if="error" class="rounded-md border border-danger-500/40 bg-danger-50 p-4 text-sm text-danger-600">
      {{ error }}
      <button type="button" class="ml-2 cursor-pointer underline" @click="load()">{{ t('common.retry') }}</button>
    </div>
    <p v-else-if="loading && !releases.length" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="!releases.length" :title="t('whats_new.empty')" />
    <template v-else>
      <ReleaseList :releases="releases" :expanded="Math.min(unseen, 3)" :fresh="unseen" />
      <div v-if="releases.length < total" class="mt-4 text-center">
        <button type="button" :class="btnOutline('neutral')" :disabled="loading" @click="load(true)">{{ t('whats_new.load_more') }}</button>
      </div>
    </template>
  </div>
</template>
