<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { stockCutoffEvidenceApi, type CutoffEvidence } from '@/api/stockCutoff'
import { apiErrorCode } from '@/api/errors'
import { formatMoney } from '@/composables/useFormat'
import { btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'

const props = defineProps<{ date: string; initialLine?: number; initialQuantity?: string; initialAmount?: string; canWrite: boolean }>()
const emit = defineEmits<{ changed: []; close: [] }>()
const { t } = useI18n()
const data = ref<CutoffEvidence>()
const line = ref<number | ''>(props.initialLine ?? '')
const kind = ref<'invoice' | 'journal'>('invoice')
const invoice = ref<number | ''>('')
const invoiceLine = ref<number | ''>('')
const entry = ref<number | ''>('')
const quantity = ref(props.initialQuantity ?? '')
const amount = ref(props.initialAmount ?? '')
const evidence = ref('')
const error = ref('')
const busy = ref(false)
let request = 0

async function run(work: () => Promise<void>) {
  error.value = ''
  busy.value = true
  const turn = ++request
  try {
    await work()
  } catch (e) {
    if (turn === request) {
      const code = apiErrorCode(e)
      error.value = ['stock_cutoff_evidence_invalid', 'stock_cutoff_evidence_quantity', 'stock_cutoff_evidence_invoice',
        'stock_cutoff_evidence_entry', 'stock_cutoff_evidence_missing', 'period_not_open'].includes(code) ? code : 'error'
    }
  } finally {
    if (turn === request) busy.value = false
  }
}

async function lookup(withInvoice = false) {
  if (typeof line.value !== 'number' || line.value <= 0) return
  const lineId = line.value
  const invoiceId = withInvoice && typeof invoice.value === 'number' ? invoice.value : undefined
  await run(async () => {
    const turn = request
    invoiceLine.value = ''
    const result = await stockCutoffEvidenceApi.list(props.date, lineId, invoiceId)
    if (turn !== request) return
    data.value = result
    if (result.invoice_lines.length === 1 && result.invoice_lines[0]?.quantity) invoiceLine.value = result.invoice_lines[0].id
  })
}

watch([() => props.initialLine, () => props.date], () => {
  ++request
  busy.value = false
  data.value = undefined
  line.value = props.initialLine ?? ''
  quantity.value = props.initialQuantity ?? ''
  amount.value = props.initialAmount ?? ''
  invoice.value = ''
  entry.value = ''
  evidence.value = ''
  error.value = ''
  void lookup()
}, { immediate: true })


async function save() {
  if (!data.value || busy.value || !evidence.value.trim()) return
  const source = kind.value === 'invoice' && typeof invoiceLine.value === 'number'
    ? { invoice_item_id: invoiceLine.value }
    : kind.value === 'journal' && typeof entry.value === 'number' ? { journal_entry_id: entry.value, amount: amount.value.replace(',', '.') } : null
  if (!source) return
  await run(async () => {
    await stockCutoffEvidenceApi.record({ date: props.date, line_id: data.value!.line.id, quantity: quantity.value.replace(',', '.'), evidence: evidence.value, ...source })
    evidence.value = ''
    emit('changed')
    await lookup()
  })
}

async function remove(id: number) {
  if (!window.confirm(t('stock.cutoff_evidence.remove_confirm'))) return
  await run(async () => {
    await stockCutoffEvidenceApi.remove(id, props.date)
    emit('changed')
    await lookup()
  })
}
</script>

<template>
  <section class="space-y-3 rounded border border-neutral-200 p-3 text-sm" data-test="stock-cutoff-evidence">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h3 class="font-semibold">{{ t('stock.cutoff_evidence.title') }}</h3>
      <button type="button" :class="btnOutline('neutral')" @click="emit('close')">
        <TabIcon name="x" /> {{ t('stock.cutoff_evidence.close') }}
      </button>
    </div>
    <form class="flex flex-wrap items-end gap-2" @submit.prevent="lookup()">
      <label class="grid gap-1">
        {{ t('stock.cutoff_evidence.stock_line') }}
        <input v-model.number="line" class="form-input" type="number" step="1" min="1" required @input="data = undefined">
      </label>
      <button type="submit" :class="btnOutline('neutral')" :disabled="busy">
        <TabIcon name="eye" /> {{ t('stock.cutoff_evidence.show') }}
      </button>
    </form>
    <p v-if="busy" role="status">{{ t('common.loading') }}</p>
    <p v-if="error" role="alert" class="text-danger-700">{{ t(`stock.cutoff_evidence.${error}`) }}</p>
    <template v-if="data">
      <p class="font-medium">{{ data.line.doc_number }} · {{ data.line.sku }} · {{ data.line.name }} · {{ data.line.quantity }} {{ data.line.unit }}</p>
      <ul v-if="data.evidence.length" class="divide-y border-y">
        <li v-for="row in data.evidence" :key="row.id" class="space-y-1 py-2">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <RouterLink v-if="row.invoice_id" class="text-primary-700 underline" :to="{ name: 'invoice-detail', params: { id: row.invoice_id } }">
              {{ row.invoice_number || `#${row.invoice_id}` }}
            </RouterLink>
            <RouterLink v-if="row.journal_entry_id" class="text-primary-700 underline" :to="{ name: 'accounting-journal', query: { entry_id: row.journal_entry_id } }">
              {{ row.document_no || `#${row.journal_entry_id}` }}
            </RouterLink>
            <span>{{ row.decision_on }} · {{ row.quantity }} {{ data.line.unit }}</span>
            <span v-if="row.amount">{{ formatMoney(row.amount) }}</span>
            <span v-if="row.removed_on && row.removed_on <= date">{{ t('stock.cutoff_evidence.removed', { date: row.removed_on }) }}</span>
            <button v-else-if="canWrite" type="button" :class="btnOutline('danger')" :disabled="busy" @click="remove(row.id)">
              <TabIcon name="x" /> {{ t('stock.cutoff_evidence.remove') }}
            </button>
          </div>
          <p class="whitespace-pre-wrap break-words">{{ row.evidence }}</p>
        </li>
      </ul>
      <form v-if="canWrite" class="grid gap-3" @submit.prevent="save">
        <div class="flex flex-wrap items-end gap-2">
          <label class="grid gap-1">
            {{ t('stock.cutoff_evidence.kind') }}
            <select v-model="kind" class="form-select">
              <option value="invoice">{{ t('stock.cutoff_evidence.invoice') }}</option>
              <option value="journal">{{ t('stock.cutoff_evidence.journal') }}</option>
            </select>
          </label>
          <template v-if="kind === 'invoice'">
            <label class="grid gap-1">
              {{ t('stock.cutoff_evidence.invoice_id') }}
              <input v-model.number="invoice" class="form-input" type="number" step="1" min="1" @input="invoiceLine = ''; if (data) data.invoice_lines = []">
            </label>
            <button type="button" :class="btnOutline('neutral')" :disabled="busy || !invoice" @click="lookup(true)">
              <TabIcon name="eye" /> {{ t('stock.cutoff_evidence.find_invoice') }}
            </button>
            <label v-if="data.invoice_lines.length" class="grid gap-1">
              {{ t('stock.cutoff_evidence.invoice_line') }}
              <select v-model.number="invoiceLine" class="form-select" required>
                <option v-for="row in data.invoice_lines" :key="row.id" :value="row.id" :disabled="!row.quantity">
                  {{ row.invoice_number }} · {{ row.description }} · {{ row.quantity }} {{ row.unit }}
                </option>
              </select>
            </label>
          </template>
          <template v-else>
            <label class="grid gap-1">
              {{ t('stock.cutoff_evidence.entry_id') }}
              <input v-model.number="entry" class="form-input" type="number" step="1" min="1" required>
            </label>
            <label class="grid gap-1">
              {{ t('stock.cutoff_evidence.amount') }}
              <input v-model="amount" class="form-input" inputmode="decimal" required>
            </label>
          </template>
          <label class="grid gap-1">
            {{ t('stock.cutoff_evidence.quantity', { unit: data.line.unit }) }}
            <input v-model="quantity" class="form-input" inputmode="decimal" required>
          </label>
        </div>
        <p v-if="kind === 'journal'" class="text-neutral-600">{{ t('stock.cutoff_evidence.journal_hint') }}</p>
        <label class="grid gap-1">
          {{ t('stock.cutoff_evidence.note') }}
          <textarea v-model="evidence" class="form-input" rows="2" maxlength="500" required />
        </label>
        <div>
          <button type="submit" :class="btnFilled('primary')" :disabled="busy || !quantity || !(kind === 'invoice' ? invoiceLine : entry && amount)">
            <TabIcon name="check" /> {{ t('stock.cutoff_evidence.save') }}
          </button>
        </div>
      </form>
    </template>
  </section>
</template>
