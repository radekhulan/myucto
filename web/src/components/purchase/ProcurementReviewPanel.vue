<script setup lang="ts">
import { ref, watch, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import type { ProcurementTask } from '@/api/purchaseOrders'
import { useAuthStore } from '@/stores/auth'
import { formatUnitPrice } from '@/composables/useFormat'
import { btnOutlineSm } from '@/components/ui/buttonStyles'

interface Comparison {
  order_id: number
  order_number: string | null
  buyer_user_id: number | null
  buyer_name: string | null
  ordered: number
  received: number | null
  previously_billed: number
  current_billed: number | null
  remaining: number | null
  order_variance: number | null
  delivery_variance: number | null
  order_price: number | null
  invoice_price: number | null
  currency: string
  service_confirmed: boolean | null
  issues: string[]
}
interface InvoiceLine {
  invoice_item_id: number
  description: string
  stock_item_id: number | null
  unit: string
  quantity: number
  managed_allocation?: boolean
  order_line_id: number | null
  comparison: Comparison | null
}
interface Review {
  enabled: true
  editable: boolean
  orders: { id: number; order_number: string | null; order_date: string }[]
  order_lines: { id: number; description: string; stock_item_id: number | null; unit: string }[]
  lines: InvoiceLine[]
  tasks: ProcurementTask[]
  buyers: { id: number; name: string }[]
}

const props = defineProps<{ invoiceId: number }>()
const { t, n } = useI18n()
const auth = useAuthStore()
const review = ref<Review | null>(null)
const orderId = ref<number | null>(null)
const choices = ref<Record<number, number | null>>({})
const saving = ref(false)
const error = ref('')
const assignment = ref<{ item: number; issue: string; buyer: number | null; note: string } | null>(null)
const editable = computed(() => review.value?.editable && auth.canWrite('purchase_invoices'))
let requestVersion = 0

function clientPath() { return `/purchase-invoices/${props.invoiceId}/procurement-review` }

async function load() {
  if (!props.invoiceId || !auth.canRead('stock') || !auth.canRead('purchase_invoices')) return
  const version = ++requestVersion
  try {
    const data = (await api.get<Review | { enabled: false }>(clientPath(), { params: { order_id: orderId.value } })).data
    if (version === requestVersion) review.value = data.enabled ? data : null
  } catch (e) {
    if (version === requestVersion && review.value) error.value = apiErrorMessage(e)
  }
}

async function link(item: InvoiceLine, lineId: number | null, confirmed = false) {
  saving.value = true
  error.value = ''
  try {
    await api.put(clientPath(), { invoice_item_id: item.invoice_item_id, order_line_id: lineId, service_confirmed: confirmed })
    await load()
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    saving.value = false
  }
}

function eligibleLines(item: InvoiceLine) {
  return review.value?.order_lines.filter(line => item.stock_item_id === null || line.stock_item_id === item.stock_item_id) ?? []
}

function prepareAssignment(item: InvoiceLine, issue: string) {
  const buyer = item.comparison?.buyer_user_id ?? null
  assignment.value = { item: item.invoice_item_id, issue, buyer: review.value?.buyers.some(user => user.id === buyer) ? buyer : null, note: '' }
}

async function assign() {
  const draft = assignment.value
  if (!draft?.buyer) return
  saving.value = true
  error.value = ''
  try {
    await api.post(`${clientPath()}/tasks`, { invoice_item_id: draft.item, issue_code: draft.issue, user_id: draft.buyer, note: draft.note.trim() || null })
    assignment.value = null
    await load()
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    saving.value = false
  }
}

function hasOpenTask(item: InvoiceLine, issue: string) {
  return review.value?.tasks.some(task => task.purchase_invoice_item_id === item.invoice_item_id && task.issue_code === issue && task.status === 'open')
}

watch(() => props.invoiceId, () => { review.value = null; orderId.value = null; choices.value = {}; assignment.value = null; error.value = ''; void load() }, { immediate: true })
watch(orderId, () => { choices.value = {}; void load() })
</script>

<template>
  <section v-if="review" class="rounded-lg border border-neutral-200 bg-surface p-4 space-y-3">
    <h3 class="font-semibold">{{ t('flow_procurement.review') }}</h3>
    <p v-if="error" role="alert" class="text-sm text-danger-600">{{ error }}</p>
    <label v-if="editable && review.orders.length" class="block text-sm">
      {{ t('flow_procurement.choose_order') }}
      <select v-model="orderId" class="block w-full max-w-sm mt-1 rounded border border-neutral-300 px-2 py-1.5">
        <option :value="null">{{ t('flow_procurement.select') }}</option>
        <option v-for="order in review.orders" :key="order.id" :value="order.id">{{ order.order_number || `#${order.id}` }} · {{ order.order_date }}</option>
      </select>
    </label>
    <p v-if="!review.orders.length && !review.lines.some(line => line.comparison)" class="text-sm text-neutral-500">{{ t('flow_procurement.no_orders') }}</p>
    <ul class="divide-y divide-neutral-200">
      <li v-for="line in review.lines" :key="line.invoice_item_id" class="space-y-2 py-2 text-sm">
        <p class="font-medium">{{ line.description }} · {{ n(line.quantity) }} {{ line.unit }}</p>
        <template v-if="line.comparison">
          <div class="flex flex-wrap gap-3">
            <RouterLink class="text-primary-700 hover:underline" :to="`/stock/purchase-orders/${line.comparison.order_id}`">{{ line.comparison.order_number || `#${line.comparison.order_id}` }}</RouterLink>
            <span>{{ t('flow_procurement.ordered', { quantity: n(line.comparison.ordered) }) }}</span>
            <span v-if="line.comparison.received !== null">{{ t('flow_procurement.received', { quantity: n(line.comparison.received) }) }}</span>
            <span>{{ t('flow_procurement.billed', { quantity: n(line.comparison.previously_billed) }) }}</span>
            <span v-if="line.comparison.remaining !== null">{{ t('flow_procurement.remaining', { quantity: n(line.comparison.remaining) }) }}</span>
          </div>
          <p>{{ t('flow_procurement.prices', { order: formatUnitPrice(line.comparison.order_price, line.comparison.currency), invoice: formatUnitPrice(line.comparison.invoice_price, line.comparison.currency) }) }}</p>
          <p v-if="line.comparison.issues.length && line.comparison.buyer_name" class="text-neutral-600">{{ t('flow_procurement.buyer', { name: line.comparison.buyer_name }) }}</p>
          <div v-for="issue in line.comparison.issues" :key="issue" class="flex flex-wrap items-center gap-2">
            <p class="text-warning-700">{{ t(`flow_procurement.issue_${issue}`, { quantity: n((issue === 'over_ordered' ? line.comparison.order_variance : line.comparison.delivery_variance) ?? 0), unit: line.unit }) }}</p>
            <button v-if="review.buyers.length && !hasOpenTask(line, issue)" type="button" :class="btnOutlineSm()" @click="prepareAssignment(line, issue)">{{ t('flow_procurement.assign_task') }}</button>
          </div>
          <form v-if="assignment?.item === line.invoice_item_id" class="flex flex-wrap items-end gap-2" @submit.prevent="assign">
            <label>{{ t('flow_procurement.choose_buyer') }}
              <select v-model="assignment.buyer" class="block rounded border border-neutral-300 px-2 py-1.5" required>
                <option :value="null">{{ t('flow_procurement.select') }}</option>
                <option v-for="buyer in review.buyers" :key="buyer.id" :value="buyer.id">{{ buyer.name }}</option>
              </select>
            </label>
            <label class="grow">{{ t('flow_procurement.task_note') }}
              <input v-model="assignment.note" maxlength="500" class="block w-full rounded border border-neutral-300 px-2 py-1.5" />
            </label>
            <button type="submit" :class="btnOutlineSm('primary')" :disabled="saving || !assignment.buyer">{{ t('flow_procurement.assign_task') }}</button>
            <button type="button" :class="btnOutlineSm()" @click="assignment = null">{{ t('common.cancel') }}</button>
          </form>
          <div v-if="editable && !line.managed_allocation" class="flex flex-wrap gap-2">
            <button v-if="line.comparison.service_confirmed === false" type="button" :class="btnOutlineSm('primary')" :disabled="saving" @click="link(line, line.order_line_id, true)">{{ t('flow_procurement.confirm_service') }}</button>
            <button v-if="line.comparison.service_confirmed === true" type="button" :class="btnOutlineSm()" :disabled="saving" @click="link(line, line.order_line_id)">{{ t('flow_procurement.undo_service') }}</button>
            <button type="button" :class="btnOutlineSm()" :disabled="saving" @click="link(line, null)">{{ t('flow_procurement.unlink') }}</button>
          </div>
        </template>
        <div v-else-if="editable && !line.managed_allocation && orderId && eligibleLines(line).length" class="flex flex-wrap items-center gap-2">
          <select v-model="choices[line.invoice_item_id]" :aria-label="t('flow_procurement.choose_line', { line: line.description })" class="rounded border border-neutral-300 px-2 py-1.5">
            <option :value="undefined">{{ t('flow_procurement.select') }}</option>
            <option v-for="orderLine in eligibleLines(line)" :key="orderLine.id" :value="orderLine.id">{{ orderLine.description }} · {{ orderLine.unit }}</option>
          </select>
          <button type="button" :class="btnOutlineSm('primary')" :disabled="saving || !choices[line.invoice_item_id]" @click="link(line, choices[line.invoice_item_id] ?? null)">{{ t('flow_procurement.link') }}</button>
        </div>
        <p v-else-if="review.orders.length" class="text-neutral-500">{{ t('flow_procurement.no_link') }}</p>
      </li>
    </ul>
    <ul v-if="review.tasks.length" class="border-t border-neutral-200 divide-y divide-neutral-200">
      <li v-for="task in review.tasks" :key="task.id" class="space-y-1 py-2 text-sm">
        <p>{{ task.facts.description }} · {{ task.buyer_name || `#${task.assigned_to}` }} · {{ t(`flow_procurement.task_${task.status}`) }}</p>
        <p v-if="task.request_note" class="text-neutral-600">{{ task.request_note }}</p>
        <p v-if="task.resolution_note">{{ task.resolution_note }}</p>
      </li>
    </ul>
  </section>
</template>
