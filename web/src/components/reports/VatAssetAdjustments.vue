<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { reportsApi, type S78Item, type S78Overview, type S78Payload } from '@/api/reports'
import { assetsApi } from '@/api/assets'
import { apiErrorMessage } from '@/api/errors'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import DateInput from '@/components/ui/DateInput.vue'
import Modal from '@/components/ui/Modal.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'

/** Každoroční úprava odpočtu u dlouhodobého majetku (§ 78 a 78a ZDPH, ř. 60). */
const props = defineProps<{ year: number }>()
const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const canWrite = computed(() => auth.canWrite('reports.finalize'))

const data = ref<S78Overview | null>(null)
const error = ref('')
const busy = ref(false)

async function load() {
  const year = props.year
  error.value = ''
  try {
    const result = await reportsApi.s78(year)
    if (year === props.year) data.value = result
  } catch (e) {
    data.value = null
    error.value = apiErrorMessage(e)
  }
}
watch(() => props.year, load, { immediate: true })

async function saveRatio(item: S78Item, value: number | null) {
  if (value !== null && (!Number.isInteger(value) || value < 0 || value > 100)) {
    toast.error(t('reports.vatCorrections.s78.ratio_invalid'))
    return
  }
  busy.value = true
  try {
    data.value = await reportsApi.s78Ratio(item.id, props.year, value)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busy.value = false
  }
}
function onRatio(item: S78Item, event: Event) {
  const raw = (event.target as HTMLInputElement).value.trim()
  void saveRatio(item, raw === '' ? null : Number(raw))
}

async function remove(item: S78Item) {
  if (!confirm(t('reports.vatCorrections.s78.delete_confirm', { label: item.label }))) return
  try {
    await reportsApi.s78Delete(item.id)
    await load()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

// ── Zaevidování ─────────────────────────────────────────────────────────────
type Draft = Omit<S78Payload, 'original_vat' | 'original_ratio_pct'> & { original_vat: number | null; original_ratio_pct: number | null }
const drafts = ref<Draft[] | null>(null)
const card = ref<{ value: string; label: string } | null>(null)
const cardOptions = ref<{ value: string; label: string; secondary?: string }[]>([])
const blank = (): Draft => ({ label: '', acquired_on: '', period_years: 5, original_vat: null, original_ratio_pct: null, ratio_source: 'coefficient', asset_id: null })
const ready = computed(() => !!drafts.value?.every(d => d.label.trim() && d.acquired_on && typeof d.original_vat === 'number' && d.original_vat > 0
  && typeof d.original_ratio_pct === 'number'))

function openForm() {
  card.value = null
  drafts.value = [blank()]
}
async function searchCards(q: string) {
  try {
    const { items } = await assetsApi.list({ q, per_page: 20 })
    cardOptions.value = items.map(a => ({ value: String(a.id), label: a.name, secondary: a.inventory_number }))
  } catch (e) {
    cardOptions.value = []
    toast.error(apiErrorMessage(e))
  }
}
async function useCard(id: number, name: string) {
  try {
    const items = await reportsApi.s78Asset(id)
    card.value = { value: String(id), label: name }
    drafts.value = items.map(i => ({ label: i.label, acquired_on: i.acquired_on, period_years: i.period_years, original_vat: i.input_vat,
      original_ratio_pct: i.original_ratio_pct, ratio_source: i.original_ratio_pct === null ? 'coefficient' : 'usage', asset_id: id }))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}
function pickCard(value: string | null) {
  if (value === null) { openForm(); return }
  void useCard(Number(value), cardOptions.value.find(o => o.value === value)?.label ?? value)
}
async function save() {
  busy.value = true
  try {
    // Ukládá se po jednom; uložený řádek z formuláře zmizí, takže opakování po chybě nic nezdvojí.
    while (drafts.value?.length) {
      await reportsApi.s78Create({ ...drafts.value[0]!, label: drafts.value[0]!.label.trim() } as S78Payload)
      drafts.value.splice(0, 1)
    }
    drafts.value = null
    toast.success(t('reports.vatCorrections.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busy.value = false
    await load()
  }
}
</script>

<template>
  <div class="space-y-4">
    <div class="rounded-lg border border-primary-200 bg-primary-50 p-4 text-sm text-neutral-700">
      <p class="mb-1 font-medium text-primary-800">{{ t('reports.vatCorrections.s78.explainer_title') }}</p>
      <p>{{ t('reports.vatCorrections.s78.explainer_body') }}</p>
    </div>
    <p v-if="error" role="alert" class="rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-600">{{ error }}</p>

    <div v-if="data?.candidates.length" class="rounded-lg border border-warning-500/40 bg-warning-50 p-3 text-sm" data-test="s78-candidates">
      <p class="font-medium text-warning-800">{{ t('reports.vatCorrections.s78.candidates') }}</p>
      <ul class="mt-1 space-y-1">
        <li v-for="c in data.candidates" :key="c.id" class="flex flex-wrap items-center gap-2">
          <span>{{ c.name }} · {{ c.inventory_number }} · {{ formatDate(c.acquired_on) }}</span>
          <button v-if="canWrite" type="button" class="cursor-pointer font-medium text-primary-700 hover:underline" @click="useCard(c.id, c.name)">{{ t('reports.vatCorrections.s78.add_candidate') }}</button>
        </li>
      </ul>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2">
      <p v-if="data" class="text-sm text-neutral-700">
        {{ data.coefficient === null ? (data.coefficient_error ?? t('reports.vatCorrections.s78.no_coefficient')) : t('reports.vatCorrections.s78.coefficient', { year, n: data.coefficient }) }}
      </p>
      <button v-if="canWrite" type="button" :class="btnFilled('primary')" data-test="s78-add" @click="openForm">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
        {{ t('reports.vatCorrections.s78.add') }}
      </button>
    </div>

    <div v-if="data" class="overflow-hidden rounded-lg border border-neutral-200 bg-surface shadow-sm">
      <EmptyState v-if="!data.rows.length" accent="neutral" icon="archive" :title="t('reports.vatCorrections.s78.empty')" />
      <div v-else class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-neutral-50 text-xs text-neutral-600">
            <tr>
              <th class="px-3 py-2 text-left font-medium">{{ t('reports.vatCorrections.col.label') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('reports.vatCorrections.col.vat_amount') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('reports.vatCorrections.s78.original') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('reports.vatCorrections.s78.current', { year }) }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('reports.vatCorrections.s78.line60') }}</th>
              <th class="w-10 px-3 py-2"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="r in data.rows" :key="r.id" data-test="s78-row">
              <td class="px-3 py-2">
                <div class="font-medium text-neutral-900">{{ r.label }}</div>
                <div class="text-xs text-neutral-500">{{ t('reports.vatCorrections.s78.period', { date: formatDate(r.acquired_on), n: r.period_years }) }}</div>
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ formatMoney(r.original_vat) }}</td>
              <td class="px-3 py-2 text-right tabular-nums">{{ r.original_ratio_pct }} %</td>
              <td class="px-3 py-2">
                <div class="flex flex-wrap items-center gap-2">
                  <input :value="r.current_ratio_pct ?? ''" type="number" min="0" max="100" step="1" :disabled="!canWrite || busy" :aria-label="t('reports.vatCorrections.s78.current', { year })" data-test="s78-ratio"
                    class="h-9 w-20 rounded-md border px-2 text-right text-sm tabular-nums" :class="r.needs_input ? 'border-warning-500 bg-warning-50' : 'border-neutral-300'" @change="onRatio(r, $event)" /> %
                  <button v-if="canWrite && r.needs_input" type="button" class="cursor-pointer text-xs font-medium text-primary-700 hover:underline" data-test="s78-unchanged" @click="saveRatio(r, r.original_ratio_pct)">{{ t('reports.vatCorrections.s78.unchanged') }}</button>
                  <button v-else-if="canWrite && r.manual && r.ratio_source === 'coefficient'" type="button" class="cursor-pointer text-xs font-medium text-primary-700 hover:underline" @click="saveRatio(r, null)">{{ t('reports.vatCorrections.s78.use_coefficient') }}</button>
                  <span v-else-if="r.ratio_source === 'coefficient'" class="text-xs text-neutral-500">{{ t('reports.vatCorrections.s78.from_coefficient') }}</span>
                </div>
              </td>
              <td class="px-3 py-2 text-right">
                <strong class="whitespace-nowrap tabular-nums" :class="r.amount < 0 ? 'text-danger-600' : r.amount > 0 ? 'text-success-700' : 'text-neutral-500'">{{ r.needs_input ? '–' : formatMoney(r.amount) }}</strong>
                <div class="text-xs text-neutral-500">{{ r.reason }}</div>
              </td>
              <td class="px-3 py-2 text-right">
                <button v-if="canWrite" type="button" class="cursor-pointer text-danger-600 hover:text-danger-700" :title="t('common.delete')" :aria-label="t('common.delete')" @click="remove(r)">
                  <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
                </button>
              </td>
            </tr>
          </tbody>
          <tfoot class="border-t border-neutral-200 bg-neutral-50">
            <tr>
              <td colspan="4" class="px-3 py-2 font-medium">{{ t('reports.vatCorrections.s78.total', { year }) }}</td>
              <td class="px-3 py-2 text-right font-bold tabular-nums" data-test="s78-total">{{ formatMoney(data.total) }}</td>
              <td></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>

    <Modal v-if="drafts" :title="t('reports.vatCorrections.s78.form_title')" width-class="max-w-2xl" dirty @close="drafts = null">
      <div class="space-y-3 text-sm">
        <label class="block">
          <span class="mb-1 block font-medium">{{ t('reports.vatCorrections.s78.card') }}</span>
          <SearchableSelect :model-value="card?.value ?? null" :options="cardOptions" :selected-option="card" remote teleport :placeholder="t('reports.vatCorrections.s78.card_placeholder')"
            :no-results-label="t('common.no_results')" @search="searchCards" @update:model-value="pickCard" />
        </label>
        <fieldset v-for="(d, i) in drafts" :key="i" class="grid grid-cols-2 gap-3 rounded-md border border-neutral-200 p-3" :disabled="busy" data-test="s78-draft">
          <label class="col-span-2"><span class="mb-1 block">{{ t('reports.vatCorrections.col.label') }}</span>
            <input v-model="d.label" type="text" maxlength="190" class="h-9 w-full rounded-md border border-neutral-300 px-2" data-test="s78-label" /></label>
          <label><span class="mb-1 block">{{ t('reports.vatCorrections.col.acquired_on') }}</span>
            <DateInput v-model="d.acquired_on" class="h-9 w-full rounded-md border border-neutral-300 px-2" /></label>
          <label><span class="mb-1 block">{{ t('reports.vatCorrections.s78.period_label') }}</span>
            <select v-model="d.period_years" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-2">
              <option :value="5">{{ t('reports.vatCorrections.s78.years5') }}</option>
              <option :value="10">{{ t('reports.vatCorrections.s78.years10') }}</option>
            </select></label>
          <label><span class="mb-1 block">{{ t('reports.vatCorrections.s78.input_vat') }}</span>
            <input v-model.number="d.original_vat" type="number" min="0.01" step="0.01" class="h-9 w-full rounded-md border border-neutral-300 px-2 text-right" data-test="s78-vat" /></label>
          <label><span class="mb-1 block">{{ t('reports.vatCorrections.s78.original_label') }}</span>
            <input v-model.number="d.original_ratio_pct" type="number" min="0" max="100" step="1" class="h-9 w-full rounded-md border border-neutral-300 px-2 text-right" data-test="s78-original" /></label>
          <label class="col-span-2"><span class="mb-1 block">{{ t('reports.vatCorrections.s78.source') }}</span>
            <select v-model="d.ratio_source" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-2" data-test="s78-source">
              <option value="coefficient">{{ t('reports.vatCorrections.s78.source_coefficient') }}</option>
              <option value="usage">{{ t('reports.vatCorrections.s78.source_usage') }}</option>
            </select></label>
        </fieldset>
        <p class="text-xs text-neutral-600">{{ t('reports.vatCorrections.s78.form_hint') }}</p>
      </div>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" @click="drafts = null">{{ t('common.cancel') }}</button>
          <button type="button" :class="btnFilled('primary')" :disabled="!ready || busy" data-test="s78-save" @click="save">{{ t('common.save') }}</button>
        </div>
      </template>
    </Modal>
  </div>
</template>
