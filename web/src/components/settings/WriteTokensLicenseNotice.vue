<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import WorkspaceNavLink from '@/components/workspace/WorkspaceNavLink.vue'
import { formatDate } from '@/composables/useFormat'

/** Překročený počet uživatelů: odkdy jsou API tokeny jen pro čtení a co s tím. */
const props = defineProps<{
  readOnlyFrom: number
  active: number
  licensed: number
  canManage: boolean
}>()

const { t } = useI18n()
const paused = computed(() => props.readOnlyFrom * 1000 <= Date.now())
const text = computed(() => t(paused.value ? 'license.write_tokens_paused' : 'license.write_tokens_grace', {
  active: props.active,
  licensed: props.licensed,
  date: formatDate(new Date(props.readOnlyFrom * 1000).toISOString()),
}))
</script>

<template>
  <div
    class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-lg border px-4 py-3 text-sm"
    :class="paused ? 'border-danger-300 bg-danger-50 text-danger-800' : 'border-warning-300 bg-warning-50 text-warning-800'"
    role="status" data-write-tokens-notice
  >
    <div class="min-w-0 flex-1 basis-72">
      <p class="font-medium">{{ t(paused ? 'license.write_tokens_paused_title' : 'license.write_tokens_grace_title') }}</p>
      <p>{{ text }} {{ t(canManage ? 'license.write_tokens_fix' : 'license.write_tokens_ask_admin') }}</p>
    </div>
    <div v-if="canManage" class="flex flex-wrap gap-2">
      <WorkspaceNavLink to="/activation/purchase#upgrade" :class="btnFilledSm('primary')" data-write-tokens-buy>
        {{ t('license.write_tokens_buy') }}
      </WorkspaceNavLink>
      <WorkspaceNavLink to="/admin/users?tab=licence" :class="btnOutlineSm('neutral')" data-write-tokens-users>
        {{ t('license.write_tokens_users') }}
      </WorkspaceNavLink>
    </div>
  </div>
</template>
