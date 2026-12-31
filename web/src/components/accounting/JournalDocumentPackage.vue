<script setup lang="ts">
// Balíček podkladů k vyúčtování (#356): ZIP se soupiskou, originály dokladů a kontrolním
// seznamem. Bere stejný filtr a rozsah účtů jako soupiska v dialogu (buildParams), skládá
// se na pozadí a seznam ukazuje jen balíčky přihlášeného uživatele v aktuální firmě.
// Zdroj v Grantech místo filtru předá vlastní spuštění (launch); úloha i seznam jsou společné.
import { ref, computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { accountingApi, type JournalDocumentPackageJob } from '@/api/accounting'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { useSessionAwarePolling } from '@/composables/useSessionAwarePolling'
import { formatDate, formatDateTime } from '@/composables/useFormat'
import { ICONS, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'

const props = defineProps<{
  /** Parametry výběru (filtr Deníku + rozsah účtů soupisky); null = neplatný vstup, chybu ukáže rodič. */
  buildParams?: () => Record<string, unknown> | null
  /** Spuštění bez filtru Deníku (zdroj financování); nahrazuje buildParams. */
  launch?: (options: { include_accounting_document: boolean; include_payments: boolean; merged_pdf: boolean }) => Promise<{ documents: number }>
  idPrefix: string
}>()

const { t } = useI18n()
const toast = useToast()

// Účetní doklad PDF je volitelný (výchozí vypnutý). Interní doklad vytiskne každý, kdo čte
// účetnictví, takže volba má smysl vždy; doklady agend bez práva uvede kontrolní seznam.
const includeAccountingDocument = ref(false)
// Doklady o úhradě přidá server k přijatým dokladům a ostatním položkám, a jen ty, ke kterým má uživatel přístup.
const includePayments = ref(false)
// Kopie podkladů v jednom PDF pro tisk; soubory v balíčku zůstávají beze změny.
const mergedPdf = ref(false)
const jobs = ref<JournalDocumentPackageJob[]>([])
const loaded = ref(false)
const starting = ref(false)
const error = ref('')
const pollingEnabled = ref(false)

const DOWNLOAD_ERRORS = ['access_changed', 'framework_changed', 'file_unavailable', 'not_ready'] as const

const anyActive = computed(() => jobs.value.some(isActive))

function isActive(j: JournalDocumentPackageJob): boolean {
  return j.status === 'queued' || j.status === 'running'
}
function isDownloadable(j: JournalDocumentPackageJob): boolean {
  return j.status === 'completed' || j.status === 'completed_with_warnings'
}
function progressPct(j: JournalDocumentPackageJob): number {
  if (!j.total_items || j.total_items <= 0) return 0
  return Math.min(100, Math.round((j.processed / j.total_items) * 100))
}
function fmtSize(bytes: number | null): string {
  if (!bytes) return ''
  if (bytes >= 1048576) return `${(bytes / 1048576).toFixed(1)} MB`
  if (bytes >= 1024) return `${Math.round(bytes / 1024)} kB`
  return `${bytes} B`
}
function statusClass(j: JournalDocumentPackageJob): string {
  switch (j.status) {
    case 'completed': return 'bg-success-100 text-success-700'
    case 'completed_with_warnings': return 'bg-warning-100 text-warning-700'
    case 'failed': return 'bg-danger-100 text-danger-700'
    case 'cancelled': return 'bg-neutral-200 text-neutral-600'
    case 'running': return 'bg-primary-100 text-primary-700'
    default: return 'bg-warning-100 text-warning-700'
  }
}
/** Popisek výběru: zdroj financování, nebo období, rozsah účtů soupisky a příznak dalších filtrů (dimenze, hledání…). */
function selection(j: JournalDocumentPackageJob): string {
  if (j.funding) {
    const source = t('accounting.journal.document_package.source_' + j.funding.basis, { title: j.funding.title })
    return j.funding.period_from && j.funding.period_to
      ? `${source} · ${formatDate(j.funding.period_from)} – ${formatDate(j.funding.period_to)}` : source
  }
  let period = t('accounting.journal.document_package.whole_journal')
  if (j.date_from && j.date_to) period = `${formatDate(j.date_from)} – ${formatDate(j.date_to)}`
  else if (j.date_from) period = `${t('accounting.journal.document_package.from')} ${formatDate(j.date_from)}`
  else if (j.date_to) period = `${t('accounting.journal.document_package.to')} ${formatDate(j.date_to)}`
  const parts = [period]
  if (j.line_account_from && j.line_account_to) {
    parts.push(t('accounting.journal.document_package.accounts', { from: j.line_account_from, to: j.line_account_to }))
  }
  if (j.other_filters.length) parts.push(t('accounting.journal.document_package.more_filters'))
  return parts.join(' · ')
}
function downloadErrorText(code: string | null): string {
  if (!code) return ''
  return (DOWNLOAD_ERRORS as readonly string[]).includes(code)
    ? t('accounting.journal.document_package.download_error.' + code)
    : t('common.error')
}

async function loadJobs(signal?: AbortSignal) {
  try {
    const before = new Map(jobs.value.map(j => [j.id, j.status]))
    jobs.value = await accountingApi.journalDocumentPackageJobs(signal)
    for (const j of jobs.value) {
      const old = before.get(j.id)
      if (old && (old === 'queued' || old === 'running') && old !== j.status) {
        if (j.status === 'completed') toast.success(t('accounting.journal.document_package.done'))
        else if (j.status === 'completed_with_warnings' && j.merged_pdf_error && !j.failed_count) toast.warning(t('accounting.journal.document_package.done_without_merged_pdf'))
        else if (j.status === 'completed_with_warnings') toast.warning(t(j.include_payments
          ? 'accounting.journal.document_package.done_with_warnings_payments' : 'accounting.journal.document_package.done_with_warnings'))
        else if (j.status === 'failed') toast.error(j.last_error || t('common.error'))
      }
    }
  } catch (e) {
    if (!loaded.value) error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    loaded.value = true
  }
  pollingEnabled.value = anyActive.value
}

// Sdílený polling: stojí při zamčené relaci a skrytém okně a nepouští dva dotazy naráz.
useSessionAwarePolling(signal => loadJobs(signal), 2000, pollingEnabled)

async function start() {
  error.value = ''
  const params = props.launch ? {} : props.buildParams?.() ?? null
  if (params === null || anyActive.value) return
  starting.value = true
  try {
    const r = props.launch
      ? await props.launch({ include_accounting_document: includeAccountingDocument.value, include_payments: includePayments.value, merged_pdf: mergedPdf.value })
      : await accountingApi.journalDocumentPackageStart(params, includeAccountingDocument.value, includePayments.value, mergedPdf.value)
    toast.success(t('accounting.journal.document_package.started', { count: r.documents }))
    await loadJobs()
  } catch (e: any) {
    error.value = apiErrorMessage(e, t('common.error'))
    // Rozpracovaný balíček (jiný panel, dvojklik): ukázat ho v seznamu a sledovat jeho průběh.
    if (e?.response?.data?.error?.code === 'already_running') await loadJobs()
  } finally {
    starting.value = false
  }
}

async function cancelJob(j: JournalDocumentPackageJob) {
  try {
    await accountingApi.journalDocumentPackageCancel(j.id)
    await loadJobs()
  } catch (e) {
    toast.error(apiErrorMessage(e, t('common.error')))
  }
}

async function deleteJob(j: JournalDocumentPackageJob) {
  if (!confirm(t('accounting.journal.document_package.delete_confirm'))) return
  try {
    await accountingApi.journalDocumentPackageDelete(j.id)
  } catch (e) {
    toast.error(apiErrorMessage(e, t('common.error')))
    return
  }
  await loadJobs()
}

async function downloadJob(j: JournalDocumentPackageJob) {
  if (!isDownloadable(j)) return
  // Nejdřív kontrola přístupů a souboru, ať chybu ukáže aplikace. Pak odkaz s atributem download:
  // nevzniká okno (blokátor oken po await, prázdná karta ve Firefoxu) a ZIP se nenačítá do paměti.
  let current: JournalDocumentPackageJob
  try {
    current = await accountingApi.journalDocumentPackageJob(j.id)
  } catch (e) {
    toast.error(apiErrorMessage(e, t('common.error')))
    await loadJobs()
    return
  }
  jobs.value = jobs.value.map(x => (x.id === current.id ? current : x))
  if (current.download_error) {
    toast.error(downloadErrorText(current.download_error))
    return
  }
  const link = document.createElement('a')
  link.href = accountingApi.journalDocumentPackageDownloadUrl(j.id)
  link.download = ''
  document.body.appendChild(link)
  link.click()
  link.remove()
}

onMounted(() => { void loadJobs() })
</script>

<template>
  <section class="border-t border-neutral-200 pt-3 space-y-3" data-test="document-package">
    <div>
      <h3 class="text-sm font-semibold text-neutral-800">{{ t('accounting.journal.document_package.title') }}</h3>
      <p class="text-sm text-neutral-600 mt-1">{{ t('accounting.journal.document_package.hint') }}</p>
    </div>
    <label :for="`${idPrefix}-package-accounting-document`" class="flex items-start gap-2 text-sm text-neutral-700 cursor-pointer">
      <input :id="`${idPrefix}-package-accounting-document`" v-model="includeAccountingDocument" type="checkbox"
        class="mt-0.5 rounded border-neutral-300" data-test="document-package-accounting-document" />
      <span>{{ t('accounting.journal.document_package.include_accounting_document') }}</span>
    </label>
    <label :for="`${idPrefix}-package-payments`" class="flex items-start gap-2 text-sm text-neutral-700 cursor-pointer">
      <input :id="`${idPrefix}-package-payments`" v-model="includePayments" type="checkbox"
        class="mt-0.5 rounded border-neutral-300" data-test="document-package-payments" />
      <span>{{ t('accounting.journal.document_package.include_payments') }}</span>
    </label>
    <label :for="`${idPrefix}-package-merged-pdf`" class="flex items-start gap-2 text-sm text-neutral-700 cursor-pointer">
      <input :id="`${idPrefix}-package-merged-pdf`" v-model="mergedPdf" type="checkbox"
        class="mt-0.5 rounded border-neutral-300" data-test="document-package-merged-pdf" />
      <span>{{ t('accounting.journal.document_package.merged_pdf') }}</span>
    </label>
    <div class="flex flex-wrap items-center gap-2">
      <button type="button" :class="btnOutline('primary')" class="whitespace-nowrap" :disabled="starting || anyActive"
        data-test="document-package-start" @click="start">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.archive" /></svg>
        {{ starting ? t('accounting.journal.document_list_preparing') : t('accounting.journal.document_package.start') }}
      </button>
      <span v-if="anyActive" class="text-xs text-neutral-500">{{ t('accounting.journal.document_package.one_at_a_time') }}</span>
    </div>
    <div v-if="error" class="text-sm text-danger-500" role="alert" data-test="document-package-error">{{ error }}</div>

    <ul v-if="jobs.length" class="divide-y divide-neutral-100 border border-neutral-200 rounded-md" data-test="document-package-jobs">
      <li v-for="j in jobs" :key="j.id" class="px-3 py-2" :data-test="`document-package-job-${j.id}`">
        <!-- Dva sloupce: popis výběru se zalamuje uvnitř levého (aspoň 16rem), akce drží pravý
             sloupec pohromadě; v úzkém dialogu nebo panelu jdou akce pod popis (podle šířky řádku, ne okna). -->
        <div class="flex items-start gap-x-3 gap-y-2 flex-wrap">
          <div class="min-w-0 grow basis-64" data-test="document-package-job-info">
            <div class="flex items-start gap-2">
              <span class="shrink-0 text-xs font-semibold px-2 py-0.5 rounded whitespace-nowrap" :class="statusClass(j)">
                {{ t('accounting.journal.document_package.status.' + j.status) }}
              </span>
              <span class="min-w-0 text-sm text-neutral-800 break-words" data-test="document-package-selection">{{ selection(j) }}</span>
            </div>
            <div v-if="j.include_accounting_document || j.include_payments || j.merged_pdf || (isDownloadable(j) && j.result_size)"
              class="mt-0.5 flex flex-wrap gap-x-2 text-xs text-neutral-500">
              <span v-if="j.include_accounting_document" data-test="document-package-with-ad">
                {{ t('accounting.journal.document_package.with_accounting_document') }}
              </span>
              <span v-if="j.include_payments" data-test="document-package-with-payments">
                {{ t('accounting.journal.document_package.with_payments') }}
              </span>
              <span v-if="j.merged_pdf && !j.merged_pdf_error" data-test="document-package-with-merged-pdf">
                {{ t('accounting.journal.document_package.with_merged_pdf') }}
              </span>
              <span v-if="isDownloadable(j) && j.result_size">{{ fmtSize(j.result_size) }}</span>
            </div>
          </div>
          <div class="ml-auto shrink-0 flex flex-wrap items-center gap-2" data-test="document-package-job-actions">
            <button v-if="isActive(j)" type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap"
              :disabled="j.cancel_requested" data-test="document-package-cancel" @click="cancelJob(j)">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
              {{ t('accounting.journal.document_package.cancel') }}
            </button>
            <button v-if="isDownloadable(j)" type="button" :class="btnOutlineSm('primary')" class="whitespace-nowrap"
              data-test="document-package-download" @click="downloadJob(j)">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
              {{ t('accounting.journal.document_package.download') }}
            </button>
            <button v-if="!isActive(j)" type="button" :title="t('common.delete')" :aria-label="t('common.delete')"
              class="cursor-pointer px-2 h-8 text-neutral-400 hover:text-danger-600 rounded-md"
              data-test="document-package-delete" @click="deleteJob(j)">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
            </button>
          </div>
        </div>
        <div v-if="isActive(j)" class="mt-2">
          <div class="h-1.5 w-full rounded-full bg-neutral-200 overflow-hidden">
            <div class="h-full bg-primary-500 transition-all" :style="{ width: progressPct(j) + '%' }"></div>
          </div>
          <div class="text-[11px] text-neutral-400 mt-1 font-mono">{{ j.processed }}<span v-if="j.total_items"> / {{ j.total_items }}</span></div>
          <div v-if="j.merging_pdf" class="text-xs text-neutral-500 mt-1" data-test="document-package-merging-pdf">{{ t('accounting.journal.document_package.merging_pdf') }}</div>
        </div>
        <div v-else-if="j.status === 'completed_with_warnings' && (j.failed_count || !j.merged_pdf_error)" class="mt-1 text-xs text-warning-700">
          {{ t(j.include_payments ? 'accounting.journal.document_package.warnings_notice_payments' : 'accounting.journal.document_package.warnings_notice', { count: j.failed_count }) }}
        </div>
        <div v-else-if="j.status === 'failed' && j.last_error" class="mt-1 text-xs text-danger-600">{{ j.last_error }}</div>
        <div v-if="isDownloadable(j) && j.merged_pdf_error" class="mt-1 text-xs text-warning-700" data-test="document-package-merged-pdf-error">
          {{ j.merged_pdf_error }}
        </div>
        <div v-if="isDownloadable(j) && j.download_error" class="mt-1 text-xs text-danger-600" data-test="document-package-download-error">
          {{ downloadErrorText(j.download_error) }}
        </div>
        <div v-else-if="isDownloadable(j) && j.expires_at" class="mt-1 text-xs text-neutral-500">
          {{ t('accounting.journal.document_package.expires', { date: formatDateTime(j.expires_at) }) }}
        </div>
      </li>
    </ul>
    <p v-else-if="loaded && !error" class="text-xs text-neutral-500" data-test="document-package-empty">
      {{ t('accounting.journal.document_package.empty') }}
    </p>
  </section>
</template>
