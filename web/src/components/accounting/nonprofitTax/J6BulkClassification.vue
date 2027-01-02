<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { dimensionsApi, type DimensionType, type DimensionValue } from '@/api/dimensions'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6ClassificationAxis, J6ClassificationMode, J6ClassificationPreview, J6ClassificationRequest, J6ClassificationResult } from '@/api/nonprofitTaxJ6Types'
import ClientSearchSelect from '@/components/ui/ClientSearchSelect.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formControl, formInput, formTextarea } from '@/components/ui/formStyles'
import { journalEntryLink } from '@/utils/journalSourceLink'

/**
 * Hromadné doplnění členění podkladů daňového posouzení (J6): činnost, druh činnosti
 * a předběžné daňové zařazení všem řádkům se zjištěním, které odpovídají filtru.
 * Náhled nic nezapisuje; provedení vyžaduje odůvodnění a výslovné potvrzení a server
 * ho odmítne, když se podklady od náhledu změnily (otisk plánu). Režim „Odvodit ze střediska“
 * doplní jen Činnost podle odvozené Činnosti hodnot jiné dimenze (Firma → Dimenze).
 */
const props = defineProps<{ supplierId: number; periodId: number; account?: string | null }>()
const emit = defineEmits<{ applied: [result: J6ClassificationResult]; close: []; running: [value: boolean]; /** Zápis skončil bez odpovědi serveru a mohl proběhnout. */ uncertain: [] }>()
/** Zápis běží: zavřený panel by jeho výsledek nepředal a plocha by zůstala nad starými podklady. */
const applying = ref(false)
const { t, locale } = useI18n()

const AXES: J6ClassificationAxis[] = ['activity', 'activity_kind', 'tax_regime']
const SOURCES = ['invoice', 'purchase_invoice', 'other_item', 'manual', 'bank', 'cash', 'internal_document', 'payroll'] as const
const MODES: J6ClassificationMode[] = ['values', 'derive']
const COUNTS = ['set', 'replace', 'document', 'from_rule', 'derived', 'kept'] as const

const types = ref<DimensionType[]>([])
const values = ref<DimensionValue[]>([])
const dimensionsEnabled = ref(true)
const form = reactive({
  accounts: props.account ?? '',
  sources: [] as string[],
  partnerId: null as number | null,
  dateFrom: '',
  dateTo: '',
  values: { activity: null, activity_kind: null, tax_regime: null } as Record<J6ClassificationAxis, number | null>,
  applyRules: true,
  keepExisting: true,
  suggestRegime: true,
  kindType: null as number | null,
  kindFrom: {} as Record<number, number | null>,
  mode: 'values' as J6ClassificationMode,
  reason: '',
  confirmed: false,
})
const newKind = reactive({ code: '', name: '' })
const preview = ref<J6ClassificationPreview | null>(null)
const previewKey = ref('')
const result = ref<J6ClassificationResult | null>(null)
const loading = ref(false)
const error = ref('')

const typeByAxis = computed(() => Object.fromEntries(AXES.map(axis => [axis, types.value.find(type => type.system_key === axis) ?? null])) as Record<J6ClassificationAxis, DimensionType | null>)
function options(axis: J6ClassificationAxis): DimensionValue[] {
  const type = typeByAxis.value[axis]
  return type ? values.value.filter(value => value.type_id === type.id && value.is_active) : []
}
/** Vlastní dimenze s hodnotami, podle kterých jde určit druh činnosti (typicky Středisko). */
const kindSources = computed(() => types.value.filter(type => !type.system_key && type.is_active && values.value.some(value => value.type_id === type.id && value.is_active)))
const kindSourceValues = computed(() => values.value.filter(value => value.type_id === form.kindType && value.is_active))
const unmapped = computed(() => kindSourceValues.value.filter(value => !form.kindFrom[value.id]))
const sameName = (value: DimensionValue) => options('activity_kind').find(kind => kind.name.trim().toLowerCase() === value.name.trim().toLowerCase())?.id ?? null
watch(() => form.kindType, () => { form.kindFrom = Object.fromEntries(kindSourceValues.value.map(value => [value.id, sameName(value)])) })
const kindFrom = computed(() => Object.fromEntries(kindSourceValues.value.flatMap(value => form.kindFrom[value.id] ? [[value.id, form.kindFrom[value.id]!]] : [])) as Record<number, number>)
const missingKinds = computed(() => typeByAxis.value.activity_kind !== null && options('activity_kind').length === 0)
const request = computed<J6ClassificationRequest>(() => ({
  filter: {
    accounts: form.accounts.split(/[\s,;]+/).map(value => value.trim()).filter(Boolean),
    source_types: [...form.sources],
    partner_id: form.partnerId,
    date_from: form.dateFrom || null,
    date_to: form.dateTo || null,
  },
  values: form.mode === 'derive' ? {} : { ...form.values },
  apply_rules: form.mode === 'derive' ? false : form.applyRules,
  mode: form.mode,
  ...(form.mode === 'values' ? {
    suggest_regime: form.suggestRegime, keep_existing: form.keepExisting,
    ...(Object.keys(kindFrom.value).length ? { kind_from: kindFrom.value } : {}),
  } : {}),
}))
/** Náhled platí jen pro zadání, ze kterého vznikl; po změně filtru nebo hodnot se musí spočítat znovu. */
const previewCurrent = computed(() => preview.value !== null && previewKey.value === JSON.stringify(request.value))
const canApply = computed(() => previewCurrent.value && !preview.value!.blocked && preview.value!.line_count > 0
  && form.reason.trim() !== '' && form.confirmed && !loading.value)

function money(cents: number): string {
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}

async function run(work: () => Promise<void>) {
  loading.value = true
  error.value = ''
  try {
    await work()
  } catch (value) {
    error.value = apiErrorMessage(value, t('nonprofitTaxJ6.bulk.error'))
  } finally {
    loading.value = false
  }
}
async function loadDimensions() {
  await run(async () => {
    const overview = await dimensionsApi.overview()
    dimensionsEnabled.value = overview.enabled
    types.value = overview.types
    values.value = overview.values
  })
}
async function createKind() {
  const type = typeByAxis.value.activity_kind
  if (!type || !newKind.code.trim() || !newKind.name.trim()) return
  await run(async () => {
    const created = await dimensionsApi.createValue(type.id, { code: newKind.code.trim(), name: newKind.name.trim() })
    values.value = [...values.value, created]
    form.values.activity_kind = created.id
    newKind.code = ''
    newKind.name = ''
  })
}
/** Hodnotám dimenze bez druhu založí druh se stejným kódem a názvem; už založený druh téhož názvu použije. */
async function createKindsFromSource() {
  const type = typeByAxis.value.activity_kind
  if (!type) return
  await run(async () => {
    for (const source of unmapped.value) {
      let id = sameName(source)
      if (!id) {
        const created = await dimensionsApi.createValue(type.id, { code: source.code, name: source.name })
        values.value = [...values.value, created]
        id = created.id
      }
      form.kindFrom[source.id] = id
    }
  })
}
const filterBox = ref<HTMLElement | null>(null)
/** Nesmyslné datum se do filtru nezapíše; bez zastavení by se tiše doplnilo celé období. */
function validDates(): boolean {
  const wrong = [...filterBox.value?.querySelectorAll('input') ?? []].find(input => !input.checkValidity())
  return wrong ? wrong.reportValidity() : true
}
async function loadPreview() {
  if (!validDates()) return
  result.value = null
  form.confirmed = false
  const body = request.value
  await run(async () => {
    preview.value = await nonprofitTaxJ6Api.classificationPreview(props.supplierId, props.periodId, body)
    previewKey.value = JSON.stringify(body)
  })
}
async function apply() {
  if (!canApply.value || !preview.value || !validDates()) return
  const body = { ...request.value, plan_hash: preview.value.plan_hash, reason: form.reason.trim(), confirm: true as const }
  applying.value = true
  emit('running', true)
  let uncertain = false
  await run(async () => {
    result.value = await nonprofitTaxJ6Api.classificationApply(props.supplierId, props.periodId, body).catch((value: unknown) => {
      const status = (value as { response?: { status?: number } } | null)?.response?.status
      uncertain = !status || status >= 500
      throw value
    })
    preview.value = null
    form.confirmed = false
    emit('applied', result.value)
  })
  applying.value = false
  if (uncertain) emit('uncertain')
  emit('running', false)
}

watch(() => props.account, value => { form.accounts = value ?? '' })
onMounted(loadDimensions)
</script>

<template>
  <section class="space-y-4 rounded-lg border border-primary-200 bg-primary-50/40 p-4" data-test="bulk-classification">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h4 class="font-semibold">{{ t('nonprofitTaxJ6.bulk.title') }}</h4>
        <p class="max-w-3xl text-sm text-neutral-600">{{ t('nonprofitTaxJ6.bulk.help') }}</p>
      </div>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="bulk-close" :disabled="applying" @click="emit('close')">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.bulk.close') }}
      </button>
    </div>

    <p v-if="error" role="alert" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700" data-test="bulk-error">{{ error }}</p>
    <div v-if="!dimensionsEnabled || AXES.some(axis => !typeByAxis[axis])" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800" data-test="bulk-dimensions-missing">
      <p>{{ t('nonprofitTaxJ6.bulk.dimensionsMissing') }}</p>
      <RouterLink :to="{ name: 'company-dimensions' }" class="mt-2 inline-flex whitespace-nowrap" :class="btnOutline('primary')">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.settings" /></svg>{{ t('nonprofitTaxJ6.bulk.openDimensions') }}
      </RouterLink>
    </div>

    <fieldset ref="filterBox" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <legend class="mb-1 text-sm font-medium">{{ t('nonprofitTaxJ6.bulk.filter') }}</legend>
      <label class="text-sm">
        <span class="text-neutral-600">{{ t('nonprofitTaxJ6.bulk.accounts') }}</span>
        <input v-model="form.accounts" type="text" data-test="bulk-accounts" :class="formInput" class="mt-1" :placeholder="t('nonprofitTaxJ6.bulk.accountsPlaceholder')">
      </label>
      <label class="text-sm">
        <span class="text-neutral-600">{{ t('nonprofitTaxJ6.bulk.partner') }}</span>
        <ClientSearchSelect v-model="form.partnerId" class="mt-1 block" />
      </label>
      <label class="text-sm">
        <span class="text-neutral-600">{{ t('nonprofitTaxJ6.bulk.dateFrom') }}</span>
        <DateInput v-model="form.dateFrom" data-test="bulk-date-from" :class="formInput" />
      </label>
      <label class="text-sm">
        <span class="text-neutral-600">{{ t('nonprofitTaxJ6.bulk.dateTo') }}</span>
        <DateInput v-model="form.dateTo" data-test="bulk-date-to" :class="formInput" />
      </label>
      <div class="text-sm sm:col-span-2 lg:col-span-4">
        <span class="text-neutral-600">{{ t('nonprofitTaxJ6.bulk.sources') }}</span>
        <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1">
          <label v-for="source in SOURCES" :key="source" class="inline-flex items-center gap-1 whitespace-nowrap">
            <input v-model="form.sources" type="checkbox" :value="source" :data-test="'bulk-source-' + source">{{ t('accounting.journal.source.' + source) }}
          </label>
        </div>
        <p class="mt-1 text-xs text-neutral-500">{{ t('nonprofitTaxJ6.bulk.sourcesHint') }}</p>
      </div>
    </fieldset>

    <div>
      <p class="mb-1 text-sm font-medium">{{ t('nonprofitTaxJ6.bulk.modeLabel') }}</p>
      <div class="flex flex-wrap gap-2 border-b border-neutral-200" role="tablist" :aria-label="t('nonprofitTaxJ6.bulk.modeLabel')">
        <button v-for="mode in MODES" :key="mode" type="button" role="tab" :aria-selected="form.mode === mode"
                class="px-3 py-2 text-sm font-medium border-b-2 -mb-px whitespace-nowrap"
                :class="form.mode === mode ? 'border-primary-600 text-primary-700' : 'border-transparent text-neutral-500 hover:text-neutral-700'"
                :data-test="'bulk-mode-' + mode"
                @click="form.mode = mode">
          {{ t(mode === 'derive' ? 'nonprofitTaxJ6.bulk.modeDerive' : 'nonprofitTaxJ6.bulk.modeValues') }}
        </button>
      </div>
    </div>
    <div v-if="form.mode === 'derive'" class="space-y-1 text-sm text-neutral-600" data-test="bulk-derive-help">
      <p>{{ t('nonprofitTaxJ6.bulk.deriveHelp') }}</p>
      <p>{{ t('nonprofitTaxJ6.bulk.deriveSetup') }}
        <RouterLink :to="{ name: 'company-dimensions' }" class="ml-1 text-primary-600 hover:underline whitespace-nowrap">{{ t('nonprofitTaxJ6.bulk.openDimensions') }} →</RouterLink>
      </p>
    </div>

    <template v-if="form.mode === 'values'">
    <fieldset class="grid gap-3 sm:grid-cols-3">
      <legend class="mb-1 text-sm font-medium">{{ t('nonprofitTaxJ6.bulk.values') }}</legend>
      <label v-for="axis in AXES" :key="axis" class="text-sm">
        <span class="text-neutral-600">{{ t('nonprofitTaxJ6.bulk.axis.' + axis) }}</span>
        <select v-model="form.values[axis]" :data-test="'bulk-value-' + axis" :class="formInput" class="mt-1" :disabled="!typeByAxis[axis]">
          <option :value="null">{{ t('nonprofitTaxJ6.bulk.keep') }}</option>
          <option v-for="value in options(axis)" :key="value.id" :value="value.id">{{ value.name }}</option>
        </select>
      </label>
    </fieldset>
    <div v-if="typeByAxis.activity_kind && kindSources.length" class="space-y-2 rounded-lg border border-neutral-200 bg-surface p-3 text-sm" data-test="bulk-kind-from">
      <label class="flex flex-wrap items-center gap-2"><span class="font-medium">{{ t('nonprofitTaxJ6.bulk.kindFrom') }}</span>
        <select v-model="form.kindType" data-test="bulk-kind-type" :class="formControl">
          <option :value="null">{{ t('nonprofitTaxJ6.bulk.kindFromNone') }}</option>
          <option v-for="type in kindSources" :key="type.id" :value="type.id">{{ type.name }}</option>
        </select>
      </label>
      <p class="text-neutral-500">{{ t('nonprofitTaxJ6.bulk.kindFromHint') }}</p>
      <template v-if="form.kindType !== null">
        <div class="grid gap-x-4 gap-y-2 md:grid-cols-2">
          <label v-for="source in kindSourceValues" :key="source.id" class="grid grid-cols-2 items-center gap-2">
            <span class="min-w-0 truncate" :title="source.name">{{ source.name }}</span>
            <select v-model="form.kindFrom[source.id]" :data-test="'bulk-kind-from-' + source.id" :class="formInput">
              <option :value="null">{{ t('nonprofitTaxJ6.bulk.kindFromEmpty') }}</option>
              <option v-for="kind in options('activity_kind')" :key="kind.id" :value="kind.id">{{ kind.name }}</option>
            </select>
          </label>
        </div>
        <button v-if="unmapped.length" type="button" class="whitespace-nowrap" :class="btnOutline('primary')" data-test="bulk-kind-from-create" :disabled="loading" @click="createKindsFromSource">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.plus" /></svg>{{ t('nonprofitTaxJ6.bulk.kindFromCreate', { count: unmapped.length }) }}
        </button>
      </template>
    </div>
    <div v-if="missingKinds" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800" data-test="bulk-kind-missing">
      <p>{{ t('nonprofitTaxJ6.bulk.kindMissing') }}</p>
      <div class="mt-2 flex flex-wrap items-end gap-2">
        <label class="text-sm"><span class="block text-neutral-600">{{ t('nonprofitTaxJ6.bulk.kindCode') }}</span>
          <input v-model="newKind.code" type="text" maxlength="50" data-test="bulk-kind-code" :class="formControl" class="mt-1"></label>
        <label class="text-sm"><span class="block text-neutral-600">{{ t('nonprofitTaxJ6.bulk.kindName') }}</span>
          <input v-model="newKind.name" type="text" maxlength="100" data-test="bulk-kind-name" :class="formControl" class="mt-1"></label>
        <button type="button" class="whitespace-nowrap" :class="btnOutline('primary')" data-test="bulk-kind-create" :disabled="loading || !newKind.code.trim() || !newKind.name.trim()" @click="createKind">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.plus" /></svg>{{ t('nonprofitTaxJ6.bulk.kindCreate') }}
        </button>
      </div>
    </div>
    <label class="flex items-start gap-2 text-sm">
      <input v-model="form.suggestRegime" type="checkbox" class="mt-0.5" data-test="bulk-suggest-regime">
      <span>{{ t('nonprofitTaxJ6.bulk.suggestRegime') }}<span class="block text-neutral-500">{{ t('nonprofitTaxJ6.bulk.suggestRegimeHint') }}</span></span>
    </label>
    <label class="flex items-start gap-2 text-sm">
      <input v-model="form.keepExisting" type="checkbox" class="mt-0.5" data-test="bulk-keep-existing">
      <span>{{ t('nonprofitTaxJ6.bulk.keepExisting') }}<span class="block text-neutral-500">{{ t('nonprofitTaxJ6.bulk.keepExistingHint') }}</span></span>
    </label>
    <label class="flex items-start gap-2 text-sm">
      <input v-model="form.applyRules" type="checkbox" class="mt-0.5" data-test="bulk-apply-rules">
      <span>{{ t('nonprofitTaxJ6.bulk.applyRules') }}
        <RouterLink :to="{ name: 'company-dimensions' }" class="ml-1 text-primary-600 hover:underline whitespace-nowrap">{{ t('nonprofitTaxJ6.bulk.openRules') }} →</RouterLink>
      </span>
    </label>
    </template>

    <div class="flex flex-wrap gap-2">
      <button type="button" class="whitespace-nowrap" :class="btnOutline('primary')" data-test="bulk-preview" :disabled="loading" @click="loadPreview">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.bulk.preview') }}
      </button>
    </div>
    <p v-if="loading" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>

    <div v-if="preview" class="space-y-3" data-test="bulk-preview-result">
      <p v-if="!previewCurrent" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800" data-test="bulk-preview-stale">{{ t('nonprofitTaxJ6.bulk.previewStale') }}</p>
      <div v-if="preview.blocked" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700" data-test="bulk-blocked">
        <p>{{ preview.blocked.message }}</p>
        <RouterLink :to="{ name: 'accounting-period-closing', params: { id: periodId } }" class="mt-2 inline-flex whitespace-nowrap" :class="btnOutline('warning')">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('nonprofitTaxJ6.bulk.openClosing') }}
        </RouterLink>
      </div>
      <p class="text-sm" data-test="bulk-preview-total">{{ t('nonprofitTaxJ6.bulk.previewTotal', { lines: preview.line_count, untouched: preview.untouched_lines }) }}</p>
      <p v-if="previewCurrent && !preview.blocked && preview.line_count === 0" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800" data-test="bulk-nothing">{{ t('nonprofitTaxJ6.bulk.nothing') }}</p>
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
            <tr>
              <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.bulk.axisColumn') }}</th>
              <th v-for="key in COUNTS" :key="key" class="px-3 py-2 text-right font-medium">{{ t('nonprofitTaxJ6.bulk.count.' + key) }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="axis in AXES" :key="axis" :data-test="'bulk-axis-' + axis">
              <td class="px-3 py-2">{{ t('nonprofitTaxJ6.bulk.axis.' + axis) }}</td>
              <td v-for="key in COUNTS" :key="key" class="px-3 py-2 text-right">{{ preview.by_axis[axis][key] ?? 0 }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="preview.accounts.length" class="flex flex-wrap gap-2 text-xs" data-test="bulk-preview-accounts">
        <span v-for="account in preview.accounts" :key="account.account_code" class="rounded-full bg-neutral-100 px-3 py-1 whitespace-nowrap">
          {{ account.account_code }}: {{ account.line_count }} · {{ money(account.amount_cents) }}
        </span>
      </div>
      <template v-if="previewCurrent && !preview.blocked && preview.line_count > 0">
        <label class="block text-sm">
          <span class="text-neutral-600">{{ t('nonprofitTaxJ6.bulk.reason') }}</span>
          <textarea v-model="form.reason" rows="2" maxlength="500" data-test="bulk-reason" :class="formTextarea" class="mt-1" :placeholder="t('nonprofitTaxJ6.bulk.reasonPlaceholder')" />
        </label>
        <label class="flex items-start gap-2 text-sm">
          <input v-model="form.confirmed" type="checkbox" class="mt-0.5" data-test="bulk-confirm">
          <span>{{ t('nonprofitTaxJ6.bulk.confirm', { lines: preview.line_count }) }}</span>
        </label>
        <button type="button" class="whitespace-nowrap" :class="btnFilled('success')" data-test="bulk-apply" :disabled="!canApply" @click="apply">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.bulk.apply') }}
        </button>
      </template>
    </div>

    <div v-if="result" class="space-y-2 rounded-lg border border-success-300 bg-success-50 p-3 text-sm text-success-800" data-test="bulk-result">
      <p>{{ t('nonprofitTaxJ6.bulk.done', { changed: result.changed_lines, documented: result.documented_assignments, batch: result.batch_id }) }}</p>
      <template v-if="result.skipped_lines">
        <p class="text-warning-800" data-test="bulk-skipped">{{ t('nonprofitTaxJ6.bulk.skipped', { lines: result.skipped_lines, entries: result.skipped_entries }) }}</p>
        <ul class="space-y-1 text-warning-800">
          <li v-for="skip in result.skipped" :key="skip.entry_id" class="flex flex-wrap gap-x-2">
            <RouterLink :to="journalEntryLink(skip.entry_id)" class="font-medium text-primary-600 hover:underline whitespace-nowrap">{{ t('nonprofitTaxJ6.sourceFindings.openEntry') }} #{{ skip.entry_id }} →</RouterLink>
            <span>{{ skip.message }}</span>
          </li>
        </ul>
      </template>
    </div>
  </section>
</template>
