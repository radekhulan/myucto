<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDate, formatNumber } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'
import { btnOutline } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'
import DateInput from '@/components/ui/DateInput.vue'

type Source = { id: number; qty: string; sku: string; name: string; warehouse: string; unit: string; doc_type: string }
type Case = Source & { kind: string; doc_number: string; document_id: number; document_status: string; quantity: string
  opened_on: string; due_on: string; owner_name: string; evidence: string; closed_on?: string; resolution?: string }
const auth = useAuthStore()
const company = useSupplierStore().currentSupplierId
const { blockDemoMutation } = useDemoMode()
const { t } = useI18n()
const local = (key: string) => t('stock.deliveries.' + key)
const writable = computed(() => auth.canWrite('stock.fulfillment.write'))
const url = '/stock/fulfillment/cases'
const headers = { 'X-Supplier-Id': String(company) }
const today = appIsoDate()
const cases = ref<Case[]>([])
const total = ref(0)
const page = ref(1)
const closed = ref(false)
const source = ref('')
const lines = ref<Source[]>([])
const busy = ref(false)
const error = ref('')
const closing = ref<number>()
const resolution = ref('')
const resolved = ref(today)
const initial = () => ({ kind: 'claim', line_id: 0, quantity: '', opened_on: today, due_on: today,
  evidence: '', owner_name: '', request_key: crypto.randomUUID() })
const draft = ref(initial())
const selected = computed(() => lines.value.find(line => line.id === draft.value.line_id))
watch(source, () => { lines.value = []; draft.value.line_id = 0 })
watch(selected, line => { draft.value.quantity = line?.qty ?? '' })

async function run(action: () => Promise<void>) {
  if (busy.value) return
  error.value = ''
  busy.value = true
  try { await action() } catch (e) { error.value = apiErrorMessage(e, t('common.error')) }
  finally { busy.value = false }
}
async function load(p = 1) {
  const { data } = await api.get<{ items: Case[]; total: number }>(url, { params: { closed: Number(closed.value), page: p }, headers })
  cases.value = data.items
  total.value = data.total
  page.value = p
  closing.value = undefined
}
function search() {
  void run(async () => {
    const { data } = await api.get<{ items: Source[] }>(url, { params: { document: source.value.trim() }, headers })
    lines.value = data.items
    draft.value.line_id = data.items[0]?.id ?? 0
    if (!lines.value.length) error.value = local('missing')
  })
}
function submit() {
  if (!selected.value || blockDemoMutation()) return
  void run(async () => {
    await api.post(url, { ...draft.value, supplier_id: company }, { headers })
    draft.value = initial()
    source.value = ''
    closed.value = false
    await load()
  })
}
function finish() {
  if (!closing.value || blockDemoMutation()) return
  void run(async () => {
    await api.post(url, { supplier_id: company, case_id: closing.value, closed_on: resolved.value, resolution: resolution.value }, { headers })
    await load(cases.value.length === 1 ? Math.max(1, page.value - 1) : page.value)
  })
}
onMounted(() => run(() => load()))
</script>

<template>
  <section class="space-y-4 text-sm" data-test="delivery-cases">
    <p class="text-neutral-600">{{ local('help') }}</p>
    <div v-if="writable" class="rounded-lg border border-neutral-200 bg-surface p-4 space-y-3">
      <form class="flex items-end gap-2 flex-wrap" @submit.prevent="search">
        <label>{{ local('source') }}<input v-model.trim="source" required maxlength="120" :disabled="busy" class="form-input mt-1 block w-full" /></label>
        <button type="submit" :class="btnOutline('primary')" :disabled="busy || !source"><TabIcon name="search" />{{ local('find') }}</button>
      </form>
      <form v-if="lines.length" class="grid gap-3 md:grid-cols-3" @submit.prevent="submit">
        <label class="md:col-span-3">{{ local('line') }}
          <select v-model="draft.line_id" class="form-select mt-1 block w-full" required>
            <option v-for="line in lines" :key="line.id" :value="line.id">{{ line.warehouse }} · {{ line.sku }} · {{ line.name }} · {{ formatNumber(Number(line.qty), { maximumFractionDigits: 3 }) }} {{ line.unit }}</option>
          </select>
        </label>
        <label>{{ local('kind') }}
          <select v-model="draft.kind" class="form-select mt-1 block w-full">
            <option v-for="kind in ['claim','short','credit','transit','quarantine']" :key="kind" :value="kind"
              :disabled="kind === 'quarantine' && selected?.doc_type === 'issue'">{{ local(kind) }}</option>
          </select>
        </label>
        <label>{{ local('quantity') }}<input v-model.trim="draft.quantity" required inputmode="decimal" maxlength="16" class="form-input mt-1 block w-full" /></label>
        <label>{{ local('owner') }}<input v-model.trim="draft.owner_name" required maxlength="120" class="form-input mt-1 block w-full" /></label>
        <label>{{ local('opened') }}<DateInput v-model="draft.opened_on" :max="today" required class="form-input mt-1 block w-full" /></label>
        <label>{{ local('due') }}<DateInput v-model="draft.due_on" :min="draft.opened_on" required class="form-input mt-1 block w-full" /></label>
        <label>{{ local('evidence') }}<input v-model.trim="draft.evidence" required maxlength="500" class="form-input mt-1 block w-full" /></label>
        <p v-if="draft.kind === 'quarantine'" class="md:col-span-3 text-warning-800">{{ local('hold') }}</p>
        <div><button type="submit" :disabled="busy" :class="btnOutline('primary')"><TabIcon name="plus" />{{ local('add') }}</button></div>
      </form>
    </div>
    <p v-if="error" class="text-danger-700" role="alert">{{ error }}</p>
    <div class="flex flex-wrap items-center gap-2">
      <label>{{ local('filter') }}
        <select v-model="closed" :disabled="busy" class="form-select" @change="run(() => load())">
          <option :value="false">{{ local('open') }}</option><option :value="true">{{ local('closed') }}</option>
        </select>
      </label>
      <span>{{ total }}</span>
      <button v-if="total > 50" type="button" :disabled="busy || page <= 1" :class="btnOutline('neutral')" @click="run(() => load(page - 1))"><TabIcon name="chevronLeft" />{{ t('common.previous') }}</button>
      <button v-if="total > 50" type="button" :disabled="busy || page * 50 >= total" :class="btnOutline('neutral')" @click="run(() => load(page + 1))"><TabIcon name="chevronRight" />{{ t('common.next') }}</button>
    </div>
    <article v-for="row in cases" :key="row.id" class="rounded-lg border border-neutral-200 bg-surface p-3 space-y-2 break-words">
      <div class="flex flex-wrap items-center gap-2">
        <strong>{{ local(row.kind) }}</strong>
        <RouterLink class="row-link" :to="'/stock/documents/' + row.document_id">{{ row.doc_number }}</RouterLink>
        <span v-if="row.document_status === 'reversed'" class="text-danger-700">{{ local('reversed') }}</span>
        <span>{{ row.warehouse }} · {{ row.sku }} · {{ row.name }} · {{ formatNumber(Number(row.quantity), { maximumFractionDigits: 3 }) }} {{ row.unit }}</span>
      </div>
      <p>{{ row.owner_name }} · {{ formatDate(row.opened_on) }} · <span :class="{ 'text-danger-700 font-semibold': !row.closed_on && row.due_on < today }">{{ local('due') }} {{ formatDate(row.due_on) }}</span></p>
      <p>{{ row.evidence }}</p>
      <p v-if="row.closed_on">{{ formatDate(row.closed_on) }} · {{ row.resolution }}</p>
      <template v-else-if="writable">
        <button v-if="closing !== row.id" type="button" :disabled="busy" :class="btnOutline('primary')" @click="closing = row.id; resolution = ''; resolved = today"><TabIcon name="edit" />{{ local('resolve') }}</button>
        <form v-else class="flex flex-wrap gap-2 items-end" @submit.prevent="finish">
          <label>{{ local('date') }}<DateInput v-model="resolved" required :max="today" :min="row.opened_on" class="form-input mt-1 block w-full" /></label>
          <label class="grow">{{ local('resolution') }}<input v-model.trim="resolution" required maxlength="500" class="form-input mt-1 block w-full" /></label>
          <button type="submit" :disabled="busy" :class="btnOutline('primary')"><TabIcon name="check" />{{ local('finish') }}</button>
          <button type="button" :disabled="busy" :class="btnOutline('neutral')" @click="closing = undefined"><TabIcon name="x" />{{ t('common.cancel') }}</button>
        </form>
      </template>
    </article>
  </section>
</template>
