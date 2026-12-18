<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { downloadOpeningXlsxReport, openingXlsxApi, type OpeningBalanceXlsxPreview } from '@/api/openingXlsx'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'
import { apiErrorInfo } from '@/utils/entryForm'

const props = defineProps<{ hasRows: boolean; disabled: boolean }>()
const emit = defineEmits<{ load: [OpeningBalanceXlsxPreview] }>()
const auth = useAuthStore()
const { t, te, locale } = useI18n()
const file = ref<File | null>(null)
const preview = ref<OpeningBalanceXlsxPreview | null>(null)
const busy = ref(false)
const error = ref('')
const input = ref<HTMLInputElement | null>(null)
const money = (value: number) => new Intl.NumberFormat(locale.value, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value)

async function task(run: () => Promise<unknown>) {
  busy.value = true
  error.value = ''
  try {
    await run()
  } catch (e) {
    const info = apiErrorInfo(e)
    const key = 'openingXlsx.error.' + info.code
    error.value = te(key) ? t(key) : info.message || t('common.error')
  } finally {
    busy.value = false
  }
}

async function chooseFile(event: Event) {
  file.value = (event.target as HTMLInputElement).files?.item(0) ?? null
  preview.value = null
  if (file.value) await check(file.value)
}

function check(selected: File) {
  return task(async () => { preview.value = await openingXlsxApi.balancePreview(selected) })
}

async function addAccount(account: OpeningBalanceXlsxPreview['missing_accounts'][number]) {
  const selected = file.value
  if (!selected || !confirm(t('openingXlsx.confirm_account', { account: account.account_code, name: account.name }))) return
  await task(async () => {
    await openingXlsxApi.createAnalytic(account)
    preview.value = await openingXlsxApi.balancePreview(selected)
  })
}

function load() {
  if (!preview.value || (props.hasRows && !confirm(t('openingXlsx.replace_balance')))) return
  emit('load', preview.value)
  preview.value = null
}
function downloadTemplate() {
  return task(() => openingXlsxApi.downloadTemplate('balance'))
}

</script>

<template>
  <div class="mb-4 space-y-3">
    <div class="flex flex-wrap gap-2">
      <input ref="input" type="file" class="hidden" accept=".xlsx" :aria-label="t('openingXlsx.file')" @change="chooseFile" @click="(e: MouseEvent) => { (e.target as HTMLInputElement).value = '' }" />
      <button type="button" :class="btnOutline('primary')" :disabled="disabled || busy" @click="input?.click()">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.upload" /></svg>
        {{ t('openingXlsx.import_balance') }}
      </button>
      <button type="button" :class="btnOutline('neutral')" :disabled="busy" @click="downloadTemplate">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
        {{ t('openingXlsx.template') }}
      </button>
    </div>
    <p v-if="busy" role="status" class="text-sm text-neutral-600">{{ t('openingXlsx.working') }}</p>
    <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
    <div v-if="preview" class="space-y-2 rounded-md border border-neutral-200 p-3 text-sm">
      <p>{{ t('openingXlsx.balance_summary', { count: preview.rows.length, debit: money(preview.totals.debit), credit: money(preview.totals.credit) }) }}</p>
      <p v-if="!preview.totals.balanced" class="text-warning-800">{{ t('openingXlsx.fix_balance') }}</p>
      <ul v-if="preview.errors.length" class="max-h-56 list-disc overflow-auto px-6 text-danger-700">
        <li v-for="(issue, index) in preview.errors" :key="index">
          {{ t('openingXlsx.row_issue', { row: issue.row, message: t('openingXlsx.issue.' + issue.code, { value: issue.value ?? '' }) }) }}
        </li>
      </ul>
      <div v-if="preview.missing_accounts.length && auth.canWrite('accounting')" class="flex flex-wrap gap-2">
        <button v-for="account in preview.missing_accounts" :key="account.account_code" type="button" :class="btnOutline('primary')" :disabled="disabled || busy" @click="addAccount(account)">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
          {{ t('openingXlsx.create_account', { account: account.account_code }) }}
        </button>
      </div>
      <button type="button" :class="btnOutline('neutral')" @click="downloadOpeningXlsxReport(preview)">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
        {{ t('openingXlsx.download_report') }}
      </button>
      <button v-if="!preview.errors.length" type="button" :class="btnFilled('primary')" :disabled="disabled || busy" @click="load">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
        {{ t('openingXlsx.load_rows') }}
      </button>
    </div>
  </div>
</template>
