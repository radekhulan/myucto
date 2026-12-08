<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { EmailOversizedMessage } from '@/api/purchaseInvoiceSubmissions'
import { apiErrorMessage } from '@/api/errors'
import { formatDateTime } from '@/composables/useFormat'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'

/**
 * Zprávy, které skener schránky kvůli velikosti nestáhl. Uživatel je zpracuje ručně
 * (příloha z pošty → nahrání dokladu) a pak je skryje jako vyřízené.
 */
const props = defineProps<{
  messages: EmailOversizedMessage[]
  limitMb: number
  dismiss: (id: number) => Promise<unknown>
  canDismiss?: boolean
  uploadPath?: string | null
}>()
const emit = defineEmits<{ dismissed: [id: number] }>()

const { t } = useI18n()
const busy = ref<number | null>(null)
const error = ref('')

function sizeMb(bytes: number | null): string {
  return bytes ? (bytes / 1024 / 1024).toFixed(1) : '?'
}

async function hide(id: number) {
  if (busy.value !== null) return
  busy.value = id
  error.value = ''
  try {
    await props.dismiss(id)
    emit('dismissed', id)
  } catch (e) {
    error.value = t('email_oversized.dismiss_failed', { message: apiErrorMessage(e) })
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <div v-if="messages.length > 0" id="email-oversized" class="rounded-md border border-warning-500/40 bg-warning-50 p-3 space-y-2 scroll-mt-4" data-testid="email-oversized">
    <p class="font-medium text-warning-700">{{ t('email_oversized.title', { n: messages.length }) }}</p>
    <p class="text-sm text-warning-700">{{ t('email_oversized.hint', { limit: limitMb }) }}</p>
    <ul class="divide-y divide-warning-500/20 border border-warning-500/30 rounded-md bg-surface">
      <li v-for="m in messages" :key="m.id" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm" data-testid="email-oversized-item">
        <div class="min-w-0">
          <p class="font-medium text-neutral-800 break-words">{{ m.subject || t('email_oversized.no_subject') }}</p>
          <p class="text-xs text-neutral-500 flex flex-wrap gap-x-3">
            <span v-if="m.sender" class="break-all">{{ m.sender }}</span>
            <span v-if="m.message_date">{{ t('email_oversized.received', { date: formatDateTime(m.message_date) }) }}</span>
            <span v-else>{{ t('email_oversized.skipped', { date: formatDateTime(m.processed_at) }) }}</span>
            <span>{{ t('email_oversized.size', { size: sizeMb(m.message_size) }) }}</span>
            <span v-if="m.imap_account_name">{{ t('email_oversized.mailbox', { name: m.imap_account_name }) }}</span>
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <RouterLink v-if="uploadPath" :to="uploadPath" :class="btnOutline('primary')" class="whitespace-nowrap" data-testid="email-oversized-upload">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" /></svg>
            {{ t('email_oversized.upload') }}
          </RouterLink>
          <button v-if="canDismiss" type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :disabled="busy !== null"
            data-testid="email-oversized-dismiss" @click="hide(m.id)">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t('email_oversized.dismiss') }}
          </button>
        </div>
      </li>
    </ul>
    <p v-if="error" class="text-sm text-danger-600" data-testid="email-oversized-error">{{ error }}</p>
  </div>
</template>
