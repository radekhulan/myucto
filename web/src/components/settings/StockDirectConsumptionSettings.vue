<script setup lang="ts">
import { computed, reactive, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { stockApi, type StockItemSearchResult } from '@/api/stock'
import { useSupplierStore } from '@/stores/supplier'
import { btnOutline } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDate } from '@/composables/useFormat'

interface Rule {
  id: number
  stock_item_id: number
  sku: string
  name: string
  starts_on: string
  ends_on: string
  policy_ref: string
  reason: string
}

const { t } = useI18n()
const supplier = useSupplierStore()
const { blockDemoMutation } = useDemoMode()
const startsId = useId()
const endsId = useId()
const draft = reactive({ stock_item_id: null as number | null, starts_on: '', ends_on: '', policy_ref: '', reason: '' })
const query = ref('')
const items = ref<StockItemSearchResult[]>([])
const rules = ref<Rule[]>([])
const error = ref('')
const busy = ref(false)
const scope = computed(() => ({ headers: { 'X-Supplier-Id': String(supplier.currentSupplierId) } }))

async function load() {
  const id = supplier.currentSupplierId
  rules.value = []
  if (!id) return
  try {
    const { data } = await api.get<{ rules: Rule[] }>('/stock/direct-consumption', scope.value)
    if (supplier.currentSupplierId === id) rules.value = data.rules
  } catch (reason) {
    if (supplier.currentSupplierId === id) error.value = apiErrorMessage(reason)
  }
}

let searchVersion = 0
async function search() {
  const request = ++searchVersion
  const company = supplier.currentSupplierId
  draft.stock_item_id = null
  items.value = []
  error.value = ''
  if (!query.value.trim()) return
  try {
    const matches = await stockApi.searchItems(query.value.trim(), 25)
    if (request === searchVersion && company === supplier.currentSupplierId) {
      items.value = matches.filter(item => item.item_type === 'material')
      if (!items.value.length) error.value = t('stock.direct_consumption.empty')
    }
  } catch (reason) {
    if (request === searchVersion && company === supplier.currentSupplierId) error.value = apiErrorMessage(reason)
  }
}

async function approve() {
  if (busy.value || !draft.stock_item_id || blockDemoMutation()) return
  busy.value = true
  error.value = ''
  try {
    await api.post('/stock/direct-consumption', draft, scope.value)
    Object.assign(draft, { stock_item_id: null, starts_on: '', ends_on: '', policy_ref: '', reason: '' })
    await load()
  } catch (reason) {
    error.value = apiErrorMessage(reason)
  } finally {
    busy.value = false
  }
}

watch(() => supplier.currentSupplierId, () => {
  draft.stock_item_id = null
  query.value = ''
  items.value = []
  error.value = ''
  void load()
}, { immediate: true })
</script>

<template>
  <section data-test="direct-consumption-settings" class="space-y-3 rounded-md border border-neutral-200 p-4">
    <h3 class="font-semibold">{{ t('stock.direct_consumption.title') }}</h3>
    <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
    <form class="grid gap-3 sm:grid-cols-2" @submit.prevent="approve">
      <div class="grid gap-1">
        <label class="grid gap-1 text-sm">{{ t('stock.direct_consumption.search') }}<input v-model="query" class="form-input" @keydown.enter.prevent="search" /></label>
        <button type="button" :class="btnOutline('neutral')" @click="search"><TabIcon name="search" />{{ t('stock.direct_consumption.search') }}</button>
      </div>
      <label class="grid content-start gap-1 text-sm">{{ t('stock.direct_consumption.material') }}
        <select v-model="draft.stock_item_id" class="form-select" required>
          <option :value="null">{{ t('stock.direct_consumption.select') }}</option>
          <option v-for="item in items" :key="item.id" :value="item.id">{{ item.sku }} · {{ item.name }}</option>
        </select>
      </label>
      <div class="grid gap-1 text-sm"><label :for="startsId">{{ t('stock.direct_consumption.starts') }}</label><DateInput v-model="draft.starts_on" :input-id="startsId" required /></div>
      <div class="grid gap-1 text-sm"><label :for="endsId">{{ t('stock.direct_consumption.ends') }}</label><DateInput v-model="draft.ends_on" :input-id="endsId" :min="draft.starts_on" required /></div>
      <label class="grid gap-1 text-sm">{{ t('stock.direct_consumption.policy') }}<input v-model="draft.policy_ref" class="form-input" maxlength="255" required /></label>
      <label class="grid gap-1 text-sm">{{ t('stock.direct_consumption.reason') }}<input v-model="draft.reason" class="form-input" maxlength="1000" required /></label>
      <div><button type="submit" :class="btnOutline('primary')" :disabled="busy"><TabIcon name="check" />{{ t('stock.direct_consumption.approve') }}</button></div>
    </form>
    <ul class="divide-y divide-neutral-200">
      <li v-for="rule in rules" :key="rule.id" class="py-2 text-sm">
        <strong>{{ rule.sku }} · {{ rule.name }}</strong> · {{ formatDate(rule.starts_on) }} - {{ formatDate(rule.ends_on) }}
        <p>{{ rule.policy_ref }} · {{ rule.reason }}</p>
      </li>
    </ul>
  </section>
</template>
