<script setup lang="ts">
import { onActivated, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { procurementApi, type ProcurementBudget, type ProcurementBudgetInput, type ProcurementLookups } from '@/api/procurement'
import { apiErrorMessage } from '@/api/errors'
import { formatMoney } from '@/composables/useFormat'
import { useDemoMode } from '@/composables/useDemoMode'
import { useToast } from '@/composables/useToast'
import { appIsoDate, appYear } from '@/utils/date'
import { dimensionLabel, fieldClass, labelClass } from '@/pages/procurement/procurementModel'
import EmptyState from '@/components/ui/EmptyState.vue'
import Modal from '@/components/ui/Modal.vue'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'

const props = defineProps<{ lookups: ProcurementLookups }>()
const { t } = useI18n()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const year = ref(Number(appYear()))
const yearInput = ref(year.value)
const rows = ref<ProcurementBudget[]>([])
const loading = ref(false)
const failed = ref(false)
const draft = ref<ProcurementBudgetInput | null>(null)
const busy = ref(false)
const error = ref('')
let generation = 0

const amountFields = ['limit_czk', 'reserved_czk', 'spent_czk', 'available_czk'] as const

async function load() {
  const request = ++generation
  loading.value = true
  failed.value = false
  try {
    const data = await procurementApi.budgets(year.value)
    if (request === generation) rows.value = data.items
  } catch {
    if (request === generation) failed.value = true
  } finally {
    if (request === generation) loading.value = false
  }
}

function open(row?: ProcurementBudget) {
  const defaultMonth = year.value === Number(appYear()) ? appIsoDate().slice(0, 7) : `${year.value}-01`
  draft.value = row ? { dimension_id: row.dimension_id, period: row.period, limit_czk: row.limit_czk, revision: row.revision, owner_id: row.owner_id ?? null }
    : { dimension_id: null, period: defaultMonth, limit_czk: '', revision: 0, owner_id: null }
  error.value = ''
}

function showYear() {
  if (Number.isInteger(yearInput.value) && yearInput.value >= 1000 && yearInput.value <= 9999) year.value = yearInput.value
}

async function save() {
  if (!draft.value || busy.value || !props.lookups.can_manage || blockDemoMutation()) return
  const selected = draft.value
  busy.value = true
  error.value = ''
  try {
    await procurementApi.saveBudget(selected)
    draft.value = null
    toast.success(t('procurement.budget.saved'))
    await load()
  } catch (reason) {
    error.value = apiErrorMessage(reason, t('errors.generic'))
  } finally {
    busy.value = false
  }
}

watch(year, load, { immediate: true })
onActivated(() => {
  if (!loading.value && !draft.value) void load()
})
</script>

<template>
  <div class="space-y-3" data-test="procurement-budgets">
    <div class="flex flex-wrap items-end justify-between gap-2">
      <form class="flex flex-wrap items-end gap-2" @submit.prevent="showYear">
        <label :class="labelClass">
          {{ t('procurement.budget.year') }}
          <input v-model.number="yearInput" type="number" step="1" min="1000" max="9999" required :class="fieldClass" />
        </label>
        <button type="submit" :class="btnOutline('primary')">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
          {{ t('common.filter') }}
        </button>
      </form>
      <button v-if="lookups.can_manage" type="button" :class="btnFilled('primary')" @click="open()">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
        {{ t('procurement.budget.add') }}
      </button>
    </div>
    <p v-if="loading" role="status" class="py-8 text-center text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="failed" boxed variant="failed" @action="load" />
    <EmptyState v-else-if="!rows.length" boxed icon="coin" :title="t('procurement.empty.budgets')" />
    <div v-else class="overflow-x-auto rounded-lg border border-neutral-200 bg-surface">
      <ul class="divide-y divide-neutral-200 text-sm md:hidden">
        <li v-for="row in rows" :key="row.id" class="space-y-3 p-3">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0 flex-1 wrap-anywhere">
              <p class="font-semibold">{{ row.dimension_id ? dimensionLabel(lookups.dimensions, row.dimension_id) : t('procurement.budget.whole_company') }}</p>
              <p class="text-xs text-neutral-600">{{ row.period }}<span v-if="row.owner_name"> · {{ row.owner_name }}</span></p>
            </div>
            <button v-if="lookups.can_manage" type="button" :class="btnOutlineSm('primary')" @click="open(row)">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
              {{ t('common.edit') }}
            </button>
          </div>
          <dl class="space-y-1">
            <div v-for="key in amountFields" :key="key" class="flex flex-wrap justify-between gap-x-2">
              <dt class="text-neutral-600">{{ t(`procurement.budget.${key}`) }}</dt>
              <dd class="ml-auto font-mono" :class="{ 'font-semibold text-danger-700': key === 'available_czk' && Number(row.available_czk) < 0 }">
                {{ formatMoney(row[key]) }}
              </dd>
            </div>
          </dl>
        </li>
      </ul>
      <table class="hidden w-full text-sm md:table">
        <thead class="bg-neutral-50 text-left text-xs text-neutral-600">
          <tr>
            <th class="px-3 py-2">{{ t('procurement.budget.period') }}</th>
            <th class="px-3 py-2">{{ t('procurement.fields.dimensions') }}</th>
            <th class="px-3 py-2">{{ t('procurement.budget.owner') }}</th>
            <th v-for="key in amountFields" :key="key" class="px-3 py-2 text-right">{{ t(`procurement.budget.${key}`) }}</th>
            <th v-if="lookups.can_manage" class="px-3 py-2"><span class="sr-only">{{ t('common.actions') }}</span></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-200">
          <tr v-for="row in rows" :key="row.id" class="hover:bg-neutral-50">
            <td class="whitespace-nowrap px-3 py-2">{{ row.period }}</td>
            <td class="px-3 py-2">{{ row.dimension_id ? dimensionLabel(lookups.dimensions, row.dimension_id) : t('procurement.budget.whole_company') }}</td>
            <td class="px-3 py-2">{{ row.owner_name || '—' }}</td>
            <td v-for="key in amountFields" :key="key" class="whitespace-nowrap px-3 py-2 text-right font-mono"
              :class="{ 'font-semibold text-danger-700': key === 'available_czk' && Number(row.available_czk) < 0 }">
              {{ formatMoney(row[key]) }}
            </td>
            <td v-if="lookups.can_manage" class="px-3 py-2">
              <button type="button" :class="btnOutlineSm('primary')" @click="open(row)">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
                {{ t('common.edit') }}
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <Modal v-if="draft" :title="t(draft.revision ? 'procurement.budget.edit' : 'procurement.budget.add')" width-class="max-w-lg"
      @close="!busy && (draft = null)">
      <form class="space-y-3" @submit.prevent="save">
        <label :class="labelClass">
          {{ t('procurement.budget.period') }}
          <input v-model="draft.period" type="month" :min="`${year}-01`" :max="`${year}-12`" required :readonly="!!draft.revision" :class="fieldClass" />
        </label>
        <label :class="labelClass">
          {{ t('procurement.fields.dimensions') }}
          <select v-model="draft.dimension_id" :class="fieldClass" :disabled="!!draft.revision">
            <option :value="null">{{ t('procurement.budget.whole_company') }}</option>
            <option v-if="draft.dimension_id && !lookups.dimensions.some(item => item.id === draft?.dimension_id)" :value="draft.dimension_id">#{{ draft.dimension_id }}</option>
            <option v-for="item in lookups.dimensions" :key="item.id" :value="item.id">{{ dimensionLabel(lookups.dimensions, item.id) }}</option>
          </select>
        </label>
        <label :class="labelClass">
          {{ t('procurement.budget.limit_czk') }}
          <input v-model.number="draft.limit_czk" type="number" step="0.01" min="0" required :class="fieldClass" />
        </label>
        <label :class="labelClass">
          {{ t('procurement.budget.owner') }}
          <select v-model="draft.owner_id" :class="fieldClass">
            <option :value="null">{{ t('procurement.budget.no_owner') }}</option>
            <option v-if="draft.owner_id && !lookups.users.some(user => user.id === draft?.owner_id)" :value="draft.owner_id">#{{ draft.owner_id }}</option>
            <option v-for="user in lookups.users" :key="user.id" :value="user.id">{{ user.name }}</option>
          </select>
        </label>
        <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
        <div class="flex flex-wrap gap-2">
          <button type="submit" :disabled="busy" :class="btnFilled('primary')">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
            {{ t('common.save') }}
          </button>
          <button type="button" :disabled="busy" :class="btnOutline('neutral')" @click="draft = null">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('common.cancel') }}
          </button>
        </div>
      </form>
    </Modal>
  </div>
</template>
