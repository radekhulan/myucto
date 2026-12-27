<script setup lang="ts">
import AiAssistantContextButton from '@/components/ai/AiAssistantContextButton.vue'
import { ref, computed, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { reportsApi, type KhVariant } from '@/api/reports'
import { apiErrorMessage } from '@/api/errors'
import { useYearOptions } from '@/composables/useYearOptions'
import { useVatReportPeriod } from '@/composables/useVatReportPeriod'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'
import { downloadApiFile } from '@/utils/downloadFile'
import DateInput from '@/components/ui/DateInput.vue'
import PendingApprovalVatNotice from '@/components/reports/PendingApprovalVatNotice.vue'
import CounterpartyDicVatNotice from '@/components/reports/CounterpartyDicVatNotice.vue'
import VatBookSectionActions from '@/components/reports/VatBookSectionActions.vue'
import SubmissionDeadlineCard from '@/components/reports/SubmissionDeadlineCard.vue'

const { t, locale } = useI18n()
const router = useRouter()
const auth = useAuthStore()

const { year, month, periodOverride, effectivePeriod, settings, ready, settingsError, initialize } = useVatReportPeriod('kh')

// PO musí vždy měsíčně (§ 101e/1); FO může kvartálně (§ 101e/2).
const isLegalEntity = computed(() => settings.value?.taxpayer_type === 'po')
const currentQuarter = computed(() => Math.ceil(month.value / 3))

function setQuarter(q: number) {
  month.value = q * 3
}

const preview = ref<Awaited<ReturnType<typeof reportsApi.khPreview>> | null>(null)
// Odkaz do Knihy DPH nese období, za které je náhled skutečně načtený.
const loadedPeriod = ref<{ year: number; month: number; period: 'monthly' | 'quarterly' } | null>(null)
function sectionBookRoute(section: string) {
  // Rychlá odpověď na výzvu jen potvrzuje podání nebo posílá nulové KH, doklady za ní nejsou.
  if (!loadedPeriod.value || preview.value?.summary.is_vyzva_odpoved) return null
  return { path: '/reports/dph-book', query: { ...loadedPeriod.value, kh_section: section, remember: '0' } }
}
const loading = ref(true)
const error = ref('')
const postFilingDocs = computed(() => preview.value?.post_filing_changes?.documents ?? [])
function formatAmount(value: number): string {
  return new Intl.NumberFormat(locale.value, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value)
}

type KhSectionRow = {
  code: 'A.1' | 'A.2' | 'A.4' | 'A.5' | 'B.1' | 'B.2' | 'B.3'
  labelKey: string
  count: number
  aggregated: boolean
}

function correctionCounts(section: KhSectionRow['code']): string {
  if (section !== 'A.4' && section !== 'B.2') return ''
  return Object.entries(preview.value?.summary.correction_counts?.[section] ?? {})
    .map(([code, count]) => `${code} (${count})`).join(', ')
}

const sectionARows = computed<KhSectionRow[]>(() => preview.value ? [
  { code: 'A.1', labelKey: 'reports.kh.a1_label', count: preview.value.summary.a1_count, aggregated: false },
  { code: 'A.2', labelKey: 'reports.kh.a2_label', count: preview.value.summary.a2_count, aggregated: false },
  { code: 'A.4', labelKey: 'reports.kh.a4_label', count: preview.value.summary.a4_count, aggregated: false },
  { code: 'A.5', labelKey: 'reports.kh.a5_label', count: preview.value.summary.a5_count_aggregated, aggregated: true },
] : [])

const sectionBRows = computed<KhSectionRow[]>(() => preview.value ? [
  { code: 'B.1', labelKey: 'reports.kh.b1_label', count: preview.value.summary.b1_count, aggregated: false },
  { code: 'B.2', labelKey: 'reports.kh.b2_label', count: preview.value.summary.b2_count, aggregated: false },
  { code: 'B.3', labelKey: 'reports.kh.b3_label', count: preview.value.summary.b3_count_aggregated, aggregated: true },
] : [])

// C7' — typ podání. Následné (N/E) přijímá datum zjištění a č.j. výzvy správce daně.
const variant = ref<KhVariant>('radne')
const dZjist = ref('')
const cJedVyzvy = ref('')
const isFollowUp = computed(() => variant.value === 'nasledne' || variant.value === 'nasledne_opravne')
// Rychlá odpověď na výzvu (§ 101g) — datum zjištění nemá, č.j. výzvy je povinné.
const isVyzvaOdpoved = computed(() => variant.value === 'vyzva_nulove' || variant.value === 'vyzva_potvrzeni')
const needsVyzvaRef = computed(() => isFollowUp.value || isVyzvaOdpoved.value)

let previewSeq = 0
async function loadPreview() {
  if (!ready.value) return
  const seq = ++previewSeq
  const requestedPeriod = { year: year.value, month: month.value, period: effectivePeriod.value }
  loading.value = true
  error.value = ''
  try {
    const result = await reportsApi.khPreview(
      requestedPeriod.year, requestedPeriod.month, requestedPeriod.period,
      variant.value,
      isFollowUp.value ? dZjist.value : undefined,
      needsVyzvaRef.value ? cJedVyzvy.value : undefined,
    )
    if (seq === previewSeq) {
      preview.value = result
      loadedPeriod.value = requestedPeriod
    }
  } catch (e) {
    if (seq === previewSeq) error.value = apiErrorMessage(e)
  } finally {
    if (seq === previewSeq) loading.value = false
  }
}

const crossCheck = computed(() => preview.value?.cross_check ?? [])
const hasBlockingCrossCheck = computed(() => crossCheck.value.some(f => f.blocking))
// Mimo doklady ve schvalování brání podání i neplatné DIČ protistrany (counterparty_dic_invalid).
const hasOtherBlockingCrossCheck = computed(() => crossCheck.value.some(f => f.blocking && !f.check.startsWith('pending_approval_')))

async function downloadXml() {
  if (!ready.value || !preview.value || loading.value) return
  const acknowledge = hasBlockingCrossCheck.value
    ? confirm(t(hasOtherBlockingCrossCheck.value ? 'reports.counterparty_dic.confirm_download_anyway' : 'reports.pending_approval.confirm_download_anyway'))
    : false
  if (hasBlockingCrossCheck.value && !acknowledge) return
  try {
    await downloadApiFile(reportsApi.khDownloadUrl(
      year.value, month.value, effectivePeriod.value,
      variant.value,
      isFollowUp.value ? dZjist.value : undefined,
      needsVyzvaRef.value ? cJedVyzvy.value : undefined,
      acknowledge,
    ))
    await router.push('/reports/submissions')
  } catch (e) {
    error.value = apiErrorMessage(e)
  }
}

const monthOptions = computed(() =>
  Array.from({ length: 12 }, (_, i) =>
    new Date(2000, i, 1).toLocaleDateString(locale.value === 'en' ? 'en-US' : 'cs-CZ', { month: 'long' })
  )
)
// Distinct roky z dat (issue #33).
const yearOptions = useYearOptions('combined', year)

watch([ready, year, month, effectivePeriod, variant, dZjist, cJedVyzvy], () => {
  if (!ready.value) {
    ++previewSeq
    preview.value = null
    loadedPeriod.value = null
    loading.value = !settingsError.value
    return
  }
  void loadPreview()
})
watch(settingsError, value => {
  if (value) {
    error.value = apiErrorMessage(value)
    loading.value = false
  }
})
function retrySettings() {
  loading.value = true
  error.value = ''
  void initialize()
}
onMounted(() => { void initialize() })
</script>

<template>
  <div class="max-w-5xl">
    <!-- Topbar -->
    <div class="flex items-center justify-between mb-4 gap-3 flex-wrap">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('reports.kh.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">{{ t('reports.kh.subtitle') }}</p>
      </div>
      <div class="flex items-center gap-2 flex-wrap">
        <!-- Period toggle — pouze pro FO (PO musí vždy měsíčně) -->
        <div v-if="!isLegalEntity" class="flex rounded-md border border-neutral-300 overflow-hidden text-sm">
          <button type="button" :disabled="!ready" @click="periodOverride = 'monthly'"
            :class="effectivePeriod === 'monthly' ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-700 hover:bg-neutral-50'"
            class="cursor-pointer px-3 h-9">{{ t('reports.dph.monthly') }}</button>
          <button type="button" :disabled="!ready" @click="periodOverride = 'quarterly'"
            :class="effectivePeriod === 'quarterly' ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-700 hover:bg-neutral-50'"
            class="cursor-pointer px-3 h-9 border-l border-neutral-300">{{ t('reports.dph.quarterly') }}</button>
        </div>
        <!-- Quarter selector (quarterly) nebo month selector (monthly) -->
        <template v-if="effectivePeriod === 'quarterly'">
          <select :disabled="!ready" v-model.number="year" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
            <option v-for="y in yearOptions" :key="y" :value="y">{{ y }}</option>
          </select>
          <select :disabled="!ready" :value="currentQuarter" @change="setQuarter(Number(($event.target as HTMLSelectElement).value))"
            class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
            <option v-for="q in 4" :key="q" :value="q">Q{{ q }}</option>
          </select>
        </template>
        <template v-else>
          <select :disabled="!ready" v-model.number="month" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
            <option v-for="(label, i) in monthOptions" :key="i + 1" :value="i + 1">{{ label }}</option>
          </select>
          <select :disabled="!ready" v-model.number="year" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
            <option v-for="y in yearOptions" :key="y" :value="y">{{ y }}</option>
          </select>
        </template>
        <AiAssistantContextButton v-if="loadedPeriod && preview && variant === 'radne'" :disabled="loading"
          :context="{ kind: 'vat_control', ...loadedPeriod, intent: 'diagnose' }"
          :origin="`/reports/kh?year=${loadedPeriod.year}&month=${loadedPeriod.month}&period=${loadedPeriod.period}&remember=0`" />
        <button v-if="auth.canRead('reports.export')" type="button" @click="downloadXml" :disabled="loading || !preview"
          :class="btnOutline('primary')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
          {{ t('reports.kh.download_xml') }}
        </button>
      </div>
    </div>

    <!-- Typ podání (C7' — řádné / opravné / následné) -->
    <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-4 mb-4 flex flex-wrap items-center gap-3">
      <label class="text-sm font-medium text-neutral-700">{{ t('reports.kh.variant.label') }}</label>
      <select v-model="variant" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
        <option value="radne">{{ t('reports.kh.variant.radne') }}</option>
        <option value="opravne">{{ t('reports.kh.variant.opravne') }}</option>
        <option value="nasledne">{{ t('reports.kh.variant.nasledne') }}</option>
        <option value="nasledne_opravne">{{ t('reports.kh.variant.nasledne_opravne') }}</option>
        <option value="vyzva_nulove">{{ t('reports.kh.variant.vyzva_nulove') }}</option>
        <option value="vyzva_potvrzeni">{{ t('reports.kh.variant.vyzva_potvrzeni') }}</option>
      </select>
      <template v-if="isFollowUp">
        <label class="text-sm text-neutral-600">{{ t('reports.kh.variant.d_zjist') }}</label>
        <DateInput v-model="dZjist"
          class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm" />
      </template>
      <template v-if="needsVyzvaRef">
        <label class="text-sm text-neutral-600">{{ t('reports.kh.variant.c_jed_vyzvy') }}</label>
        <input type="text" v-model="cJedVyzvy" placeholder="99999999/99/9999-99999-999999"
          class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm w-64" />
      </template>
      <span v-if="isVyzvaOdpoved" class="text-xs text-warning-700">
        {{ t('reports.kh.variant.vyzva_hint') }}
      </span>
      <span class="text-xs text-neutral-500">{{ t('reports.kh.variant.hint') }}</span>
      <details v-if="!isVyzvaOdpoved" class="basis-full text-xs text-neutral-600">
        <summary class="cursor-pointer font-medium">{{ t('reports.kh.post_registration.title') }}</summary>
        <p class="mt-1">{{ t('reports.kh.post_registration.hint') }}</p>
      </details>
    </div>

    <div v-if="loading" class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-8 text-center text-neutral-400">{{ t('common.loading') }}…</div>
    <div v-else-if="error" class="bg-danger-50 border border-danger-500/40 text-danger-500 rounded-md p-3 text-sm flex flex-wrap items-center gap-3">
      <span>{{ error }}</span>
      <button v-if="settingsError" type="button" @click="retrySettings" :class="btnOutline('neutral')">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
        {{ t('common.retry') }}
      </button>
    </div>

    <div v-else-if="preview" class="space-y-4">
      <!-- Warnings -->
      <div v-if="preview.warnings.length > 0" class="bg-warning-50 border border-warning-500/40 rounded-md p-3 text-sm text-warning-700">
        <strong>{{ t('reports.dph.warnings') }}:</strong>
        <ul class="mt-1 list-disc list-inside">
          <li v-for="w in preview.warnings" :key="w">{{ w }}</li>
        </ul>
      </div>

      <PendingApprovalVatNotice :findings="crossCheck" />
      <CounterpartyDicVatNotice :findings="crossCheck" @changed="loadPreview" />

      <!-- Rozdíly dnešního hlášení proti podanému XML -->
      <div v-if="postFilingDocs.length > 0" data-testid="kh-post-filing"
        class="bg-warning-50 border border-warning-500/40 rounded-md p-3 text-sm text-warning-700 space-y-2">
        <strong>{{ t('reports.kh.post_filing.title') }}</strong>
        <p class="text-xs">{{ t('reports.kh.post_filing.hint') }}</p>
        <ul class="list-disc list-inside">
          <li v-for="d in postFilingDocs" :key="d.section + d.status + d.doc_number">
            <span class="font-mono">{{ d.section }}</span>
            <span v-if="d.doc_number" class="font-mono"> {{ d.doc_number }}</span>
            <span v-if="d.kh_bad_debt && d.kh_bad_debt !== 'N'"> · {{ t('reports.kh.correction_code', { code: d.kh_bad_debt }) }}</span>
            - {{ t(`reports.kh.post_filing.status.${d.status}`) }}
            <span class="text-xs text-neutral-500">
              <template v-if="d.filed">{{ t('reports.kh.post_filing.filed') }}: {{ formatAmount(d.filed.base) }} / {{ formatAmount(d.filed.vat) }}</template>
              <template v-if="d.filed && d.current"> · </template>
              <template v-if="d.current">{{ t('reports.kh.post_filing.current') }}: {{ formatAmount(d.current.base) }} / {{ formatAmount(d.current.vat) }}</template>
            </span>
          </li>
        </ul>
        <RouterLink
          v-if="preview.post_filing_changes?.submission"
          :to="`/reports/submissions/${preview.post_filing_changes.submission.id}/kh-evidence`"
          class="text-xs font-medium underline hover:no-underline"
          data-testid="kh-post-filing-evidence"
        >{{ t('reports.kh.post_filing.evidence') }}</RouterLink>
      </div>

      <!-- Deadline card -->
      <SubmissionDeadlineCard :deadline="preview.summary.submission_deadline" :filed-at="preview.summary.filed_at" />

      <!-- Sekce A — plnění s povinností přiznat daň -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <header class="px-5 py-3 border-b border-neutral-200 bg-neutral-50">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-700">{{ t('reports.kh.section_a_title') }}</h3>
        </header>
        <table class="w-full text-sm">
          <thead class="sr-only">
            <tr><th>{{ t('reports.dph.description') }}</th><th>{{ t('reports.kh.rows') }}</th><th>{{ t('common.actions') }}</th></tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="section in sectionARows" :key="section.code">
              <td class="px-5 py-2.5 text-neutral-700">
                <strong class="font-mono">{{ section.code }}</strong> - {{ t(section.labelKey) }}
                <p v-if="correctionCounts(section.code)" class="text-xs text-neutral-500">
                  {{ t('reports.kh.correction_counts', { counts: correctionCounts(section.code) }) }}
                </p>
              </td>
              <td class="px-5 py-2.5 text-right font-mono">
                {{ section.count }} {{ t(section.aggregated ? 'reports.kh.aggregated' : 'reports.kh.rows') }}
              </td>
              <td class="w-12 px-3 py-2.5 text-right">
                <VatBookSectionActions :to="sectionBookRoute(section.code)" :label="t('reports.dph_book.open_section_beside', { section: section.code })" />
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Sekce B — přijaté -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <header class="px-5 py-3 border-b border-neutral-200 bg-neutral-50">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-700">{{ t('reports.kh.section_b_title') }}</h3>
        </header>
        <table class="w-full text-sm">
          <thead class="sr-only">
            <tr><th>{{ t('reports.dph.description') }}</th><th>{{ t('reports.kh.rows') }}</th><th>{{ t('common.actions') }}</th></tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="section in sectionBRows" :key="section.code">
              <td class="px-5 py-2.5 text-neutral-700">
                <strong class="font-mono">{{ section.code }}</strong> - {{ t(section.labelKey) }}
                <p v-if="correctionCounts(section.code)" class="text-xs text-neutral-500">
                  {{ t('reports.kh.correction_counts', { counts: correctionCounts(section.code) }) }}
                </p>
              </td>
              <td class="px-5 py-2.5 text-right font-mono">
                {{ section.count }} {{ t(section.aggregated ? 'reports.kh.aggregated' : 'reports.kh.rows') }}
              </td>
              <td class="w-12 px-3 py-2.5 text-right">
                <VatBookSectionActions :to="sectionBookRoute(section.code)" :label="t('reports.dph_book.open_section_beside', { section: section.code })" />
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Tip -->
      <div class="bg-primary-50 border border-primary-200 rounded-md p-3 text-sm text-primary-700">
        💡 {{ isLegalEntity ? t('reports.kh.note_po') : t('reports.kh.note_fo') }}
      </div>
    </div>
  </div>
</template>
