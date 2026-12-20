<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import {
  gastroCourses, gastroModifiers, posGastroApi, type GastroCourse, type GastroCourseScope,
  type GastroModifier, type GastroOrder, type GastroOrderLine, type GastroTable, type GastroTicket,
} from '@/api/posGastro'
import PosGuestOrdersPanel from './PosGuestOrdersPanel.vue'
import Modal from '@/components/ui/Modal.vue'
import PosReservations from './PosReservations.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formControl, formInput } from '@/components/ui/formStyles'
import { printKitchenTicket } from './printKitchenTicket'
import { cateringBasicRateHint, unitPriceForSale, type PosLine } from './posModel'
import { formatUnitPrice } from '@/composables/useFormat'
import type { PosDisplayStatus } from './usePairedPosDisplay'

const props = defineProps<{
  supplierId: number
  draft: PosLine[]
  canCheckout: boolean
  canReadTables: boolean
  canWriteTables: boolean
  canCreateTables: boolean
  canReadKitchen: boolean
  canWriteKitchen: boolean
  pickupStatus: PosDisplayStatus
  initialPanel: 'tables' | 'kitchen'
  initialOrderId?: number
  stationView?: boolean
}>()
const emit = defineEmits<{
  close: []
  attached: [draft: PosLine[]]
  checkout: [order: GastroOrder, table: GastroTable, itemIds?: string[]]
  openPickup: []
  closePickup: []
  kitchenReady: []
}>()
const { t, locale } = useI18n()
const panel = ref<'tables' | 'kitchen' | 'reservations'>(props.initialPanel)
const reservationTable = ref<number>()
const reservationDay = ref<string>()
const tables = ref<GastroTable[]>([])
const tickets = ref<GastroTicket[]>([])
const order = ref<GastroOrder>()
const guestTable = ref<GastroTable>()
const loading = ref(true)
const busy = ref(false)
const error = ref('')
const connectionIssue = ref(false)
const showTableForm = ref(false)
const zone = ref('')
const label = ref('')
const targetTable = ref<number>()
const transferMode = ref<'move' | 'merge' | 'split'>('move')
const splitIds = ref<string[]>([])
const selectingPayment = ref(false)
const paymentIds = ref<string[]>([])
const expandedLines = ref(false)
const editingLine = ref<GastroOrderLine>()
const editQuantity = ref('')
const editNote = ref('')
const editCourse = ref<GastroCourse | ''>('')
const editModifiers = ref<GastroModifier[]>([])
const sendCourse = ref<GastroCourseScope | ''>('')
let refreshController: AbortController | undefined
let timer: ReturnType<typeof setInterval>
let visible = true

const zoneGroups = computed(() => {
  const groups = new Map<string, GastroTable[]>()
  for (const table of tables.value) {
    const group = groups.get(table.zone)
    if (group) group.push(table)
    else groups.set(table.zone, [table])
  }
  return groups
})
const table = computed(() => tables.value.find(entry => entry.id === order.value?.table_id))
const open = computed(() => order.value?.status === 'open')
const cateringRateHint = computed(() => {
  const now = new Date()
  const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
  return !!order.value && open.value && cateringBasicRateHint(order.value, today)
})
const canSelectPayment = computed(() => props.canWriteTables && props.canCheckout
  && order.value?.status === 'ready' && order.value.items.length > 1)
const validPaymentSelection = computed(() => paymentIds.value.length > 0
  && paymentIds.value.length < (order.value?.items.length ?? 0))
const unsentItems = computed(() => order.value?.items.filter(item => Number(item.quantity) > Number(item.sent_quantity)) ?? [])
const unsentCourseOptions = computed(() => {
  const available = new Set(unsentItems.value.map(item => item.course ?? 'unassigned'))
  return ([...gastroCourses, 'unassigned'] as const).filter(course => available.has(course))
})
const transferTargets = computed(() => tables.value.filter(entry => entry.id !== order.value?.table_id
  && (transferMode.value === 'merge' ? entry.order_status === 'open' : entry.order_id === null)))
const editQuantityValid = computed(() => /^\d{1,7}(?:[.,]\d{1,3})?$/.test(editQuantity.value.trim()))

const formatQuantity = computed(() => new Intl.NumberFormat(locale.value, { maximumFractionDigits: 3 }))

async function refresh(quiet = false) {
  refreshController?.abort()
  const controller = new AbortController()
  refreshController = controller
  if (!quiet) loading.value = true
  const company = props.supplierId
  const view = panel.value
  const selected = order.value
  try {
    if (view === 'kitchen') {
      const current = await posGastroApi.kitchen(company, controller.signal)
      if (!controller.signal.aborted) tickets.value = current
    } else {
      const current = await posGastroApi.tables(company, controller.signal)
      if (controller.signal.aborted) return
      tables.value = current
      if (selected && !editingLine.value && order.value?.id === selected.id) {
        const match = current.find(entry => entry.order_id === selected.id)
        if (!match || match.order_version !== selected.version || match.id !== selected.table_id) {
          const updated = await posGastroApi.order(company, selected.id, controller.signal)
          if (!controller.signal.aborted && order.value?.id === selected.id) {
            order.value = updated.status === 'open' || updated.status === 'ready' ? updated : undefined
          }
        }
      }
    }
    connectionIssue.value = false
  } catch (issue) {
    if (controller.signal.aborted) return
    connectionIssue.value = true
    if (!quiet) error.value = apiErrorMessage(issue, t('pos.gastro.load_failed'))
  } finally {
    if (refreshController === controller) loading.value = false
  }
}

async function action(work: () => Promise<void>) {
  if (busy.value) return
  refreshController?.abort()
  loading.value = false
  busy.value = true
  error.value = ''
  try {
    await work()
    if (visible) await refresh(true)
  } catch (issue) {
    if (!visible) return
    error.value = apiErrorMessage(issue, t('pos.gastro.save_failed'))
    if (apiErrorCode(issue) === 'gastro_version_conflict') {
      editingLine.value = undefined
      await refresh(true)
    }
  } finally {
    busy.value = false
  }
}

async function choose(entry: GastroTable) {
  targetTable.value = undefined
  splitIds.value = []
  editingLine.value = undefined
  expandedLines.value = false
  await action(async () => {
    if (entry.order_id) order.value = await posGastroApi.order(props.supplierId, entry.order_id)
    else if (props.canWriteTables) order.value = await posGastroApi.open(props.supplierId, entry.id)
  })
}

async function showReservationTable(id: number) {
  const entry = tables.value.find(table => table.id === id)
  order.value = undefined
  editingLine.value = undefined
  reservationTable.value = id
  panel.value = 'tables'
  if (entry?.order_id) {
    await choose(entry)
  } else {
    await nextTick()
    const card = document.getElementById(`pos-gastro-table-${id}`)
    card?.scrollIntoView({ block: 'nearest' })
    card?.focus({ preventScroll: true })
  }
}

async function addTable() {
  await action(async () => {
    await posGastroApi.addTable(props.supplierId, zone.value, label.value)
    label.value = ''
    showTableForm.value = false
  })
}

async function attachDraft() {
  const current = order.value
  if (!current || !open.value || !props.draft.length) return
  const draft = props.draft.map(line => ({ ...line }))
  await action(async () => {
    order.value = await posGastroApi.append(props.supplierId, current, draft.map(line => ({
      id: line.key,
      description: line.description,
      unit: line.unit,
      quantity: String(line.quantity),
      unit_price: unitPriceForSale(line),
      vat_rate: String(line.vatRate),
      stock_item_id: line.stockId ?? null,
      kitchen_note: '',
    })))
    if (visible) emit('attached', draft)
  })
}

function editLine(item: GastroOrderLine) {
  editingLine.value = item
  editQuantity.value = String(Number(item.quantity))
  editNote.value = item.kitchen_note
  editCourse.value = item.course ?? ''
  editModifiers.value = [...(item.modifiers ?? [])]
}

function toggleModifier(modifier: GastroModifier) {
  if (editModifiers.value.includes(modifier)) {
    editModifiers.value = editModifiers.value.filter(value => value !== modifier)
    return
  }
  const exclusive = { no_sauce: 'sauce_on_side', sauce_on_side: 'no_sauce' } as const
  const other = modifier === 'no_sauce' || modifier === 'sauce_on_side' ? exclusive[modifier] : undefined
  editModifiers.value = [...editModifiers.value.filter(value => value !== other), modifier]
}

function courseLabel(course: GastroCourseScope) { return t('pos.gastro.courses.' + course) }

function modifiersLabel(values: GastroModifier[]) {
  return values.map(modifier => t('pos.gastro.modifiers.' + modifier)).join(' · ')
}

async function saveLine(remove = false) {
  const selected = editingLine.value
  const current = order.value
  if (!selected || !current || (!remove && !editQuantityValid.value)) return
  await action(async () => {
    order.value = await posGastroApi.edit(props.supplierId, current, {
      item_id: selected.id,
      quantity: remove ? '0' : editQuantity.value.trim().replace(',', '.'),
      kitchen_note: editNote.value,
      course: editCourse.value || null,
      modifiers: editModifiers.value,
    })
    editingLine.value = undefined
  })
}

async function orderMode(value: 'here' | 'takeaway') {
  const current = order.value
  if (!current || value === current.order_mode) return
  await action(async () => { order.value = await posGastroApi.edit(props.supplierId, current, { order_mode: value }) })
}

async function command(name: 'send' | 'ready' | 'reopen' | 'cancel') {
  const current = order.value
  if (!current) return
  await action(async () => {
    const result = await posGastroApi.command(props.supplierId, current, name,
      name === 'send' && sendCourse.value ? { course: sendCourse.value } : {})
    if (name === 'send') sendCourse.value = ''
    order.value = name === 'cancel' ? undefined : result
  })
}

async function transfer() {
  const current = order.value
  const target = transferTargets.value.find(entry => entry.id === targetTable.value)
  if (!current || !target) return
  await action(async () => {
    if (transferMode.value === 'merge' && target.order_id !== null && target.order_version !== null) {
      order.value = await posGastroApi.command(props.supplierId, current, 'merge', {
        target_order_id: target.order_id, target_version: target.order_version,
      })
    } else if (transferMode.value === 'split') {
      order.value = (await posGastroApi.split(props.supplierId, current, target.id, splitIds.value)).source
    } else {
      order.value = await posGastroApi.command(props.supplierId, current, 'move', { target_table_id: target.id })
    }
    targetTable.value = undefined
    splitIds.value = []
  })
}

function printTicket(ticket: GastroTicket) {
  const title = t('pos.gastro.ticket_number', { number: ticket.id })
  const mode = t(ticket.order_mode === 'here' ? 'pos.gastro.here' : 'pos.gastro.takeaway')
  if (!printKitchenTicket(ticket, title, mode, t('pos.gastro.print_ticket'), formatQuantity.value, item => [
    item.course ? courseLabel(item.course) : '',
    modifiersLabel(item.modifiers ?? []),
  ].filter(Boolean))) {
    error.value = t('pos.gastro.print_blocked')
  }
}

async function kitchenReady(id: number) {
  await action(async () => {
    await posGastroApi.kitchenReady(props.supplierId, id)
    if (visible) emit('kitchenReady')
    tickets.value = tickets.value.filter(ticket => ticket.id !== id)
  })
}

function choosePaymentItems() {
  selectingPayment.value = !selectingPayment.value
  paymentIds.value = []
}

watch(() => order.value?.id, () => { sendCourse.value = '' })
watch(unsentCourseOptions, options => {
  if (sendCourse.value && (!options.includes(sendCourse.value) || options.length < 2)) sendCourse.value = ''
})
watch(() => [order.value?.id, order.value?.version], () => {
  selectingPayment.value = false
  paymentIds.value = []
})

watch(panel, () => {
  error.value = ''
  guestTable.value = undefined
  void refresh()
})
watch(transferMode, () => {
  targetTable.value = undefined
  splitIds.value = []
})
onMounted(() => {
  void refresh().then(() => {
    const initial = props.initialOrderId && tables.value.find(entry => entry.order_id === props.initialOrderId)
    if (initial && visible && !order.value) void choose(initial)
  })
  timer = setInterval(() => { if (!busy.value && !editingLine.value && !document.hidden) void refresh(true) }, 8000)
})
onUnmounted(() => {
  visible = false
  refreshController?.abort()
  clearInterval(timer)
})
</script>

<template>
  <component :is="stationView ? 'section' : Modal"
    v-bind="stationView ? { class: 'min-h-0 flex-1 overflow-y-auto rounded-xl bg-surface p-3 sm:p-5', 'aria-label': t('pos.gastro.kitchen') }
      : { title: t('pos.gastro.title'), widthClass: 'max-w-3xl', onClose: () => !busy && emit('close') }">
    <div class="grid min-w-0 gap-4">
      <h2 v-if="stationView" class="text-lg font-bold">{{ t('pos.gastro.kitchen') }}</h2>
      <div v-if="canReadTables" class="grid gap-1 rounded-lg bg-neutral-100 p-1"
        :class="canReadKitchen ? 'grid-cols-3' : 'grid-cols-2'" role="group" :aria-label="t('pos.gastro.title')">
        <button type="button" class="min-h-11 rounded-md px-1 text-[13px] font-semibold sm:px-2 sm:text-sm" :class="panel === 'tables' ? 'bg-surface text-primary-700 shadow-sm' : 'text-neutral-700'"
          :disabled="busy" :aria-pressed="panel === 'tables'" @click="panel = 'tables'">{{ t('pos.gastro.tables') }}</button>
        <button type="button" class="min-h-11 rounded-md px-1 text-[13px] font-semibold sm:px-2 sm:text-sm" :class="panel === 'reservations' ? 'bg-surface text-primary-700 shadow-sm' : 'text-neutral-700'"
          :disabled="busy" :aria-pressed="panel === 'reservations'" @click="panel = 'reservations'">{{ t('pos.reservations.title') }}</button>
        <button v-if="canReadKitchen" type="button" class="min-h-11 rounded-md px-1 text-[13px] font-semibold sm:px-2 sm:text-sm" :class="panel === 'kitchen' ? 'bg-surface text-primary-700 shadow-sm' : 'text-neutral-700'"
          :disabled="busy" :aria-pressed="panel === 'kitchen'" @click="panel = 'kitchen'">{{ t('pos.gastro.kitchen') }}</button>
      </div>
      <p v-if="error" role="alert" class="rounded-md bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
      <p v-else-if="connectionIssue" role="status" class="rounded-md bg-warning-50 p-3 text-sm text-warning-800">{{ t('pos.gastro.outdated') }}</p>
      <p v-if="loading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>

      <PosGuestOrdersPanel v-if="panel === 'tables' && guestTable" :key="guestTable.id"
        :supplier-id="supplierId" :table-id="guestTable.id" :can-manage="canCreateTables" :can-review="canWriteTables"
        :can-accept="order?.table_id !== guestTable.id || open" @close="guestTable = undefined" @changed="refresh(true)" />
      <template v-else-if="panel === 'tables'">
        <div v-if="order && table" class="min-w-0 space-y-3">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="break-words text-xs font-medium text-neutral-600">{{ table.zone }}</p>
              <h3 class="break-words text-lg font-bold">{{ table.label }}</h3>
            </div>
            <div v-if="!selectingPayment" class="flex flex-wrap gap-2">
              <button type="button" :class="[btnOutline('primary'), 'min-h-11']" :disabled="busy" @click="guestTable = table">
                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.qr" /></svg>
                {{ t('pos.guest.staff.inbox') }}
                <span v-if="table.guest_pending_count" class="rounded-full bg-primary-100 px-2 text-sm tabular-nums">{{ table.guest_pending_count }}</span>
              </button>
              <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy" @click="order = undefined; editingLine = undefined">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.list" /></svg>
                {{ t('pos.gastro.tables') }}
              </button>
            </div>
          </div>
          <div v-if="order.status === 'ready' && !selectingPayment" class="rounded-lg border border-success-200 bg-success-50 p-3 text-sm text-success-800" role="status">
            {{ t('pos.gastro.ready_hint') }}
          </div>
          <p v-if="cateringRateHint" class="rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-800" role="status">
            {{ t('pos.gastro.soft_drinks_rate_hint') }}
          </p>
          <div v-if="canWriteTables && open" class="flex flex-wrap items-center gap-2">
            <button v-if="draft.length" type="button" :class="[btnFilled('primary'), 'min-h-11 min-w-0 max-w-full whitespace-normal text-left']" :disabled="busy || connectionIssue" @click="attachDraft">
              <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('pos.gastro.attach', { count: draft.length }) }}
            </button>
            <label class="flex min-w-0 items-center gap-1.5 text-sm">
              <span>{{ t('pos.gastro.order_mode') }}</span>
              <select :class="[formInput, 'min-h-11 w-auto']" :disabled="busy || connectionIssue" :value="order.order_mode"
                @change="orderMode(($event.target as HTMLSelectElement).value as 'here' | 'takeaway')">
                <option value="here">{{ t('pos.gastro.here') }}</option>
                <option value="takeaway">{{ t('pos.gastro.takeaway') }}</option>
              </select>
            </label>
          </div>
          <p v-if="!order.items.length" class="rounded-lg border border-dashed border-neutral-300 p-3 text-sm text-neutral-600">{{ t('pos.gastro.empty_order') }}</p>
          <p v-if="selectingPayment && canSelectPayment" class="text-sm text-neutral-700" role="status">
            {{ t('pos.gastro.checkout_selection_hint') }}
          </p>
          <ul v-if="order.items.length" class="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-surface">
            <li v-for="item in order.items" :key="item.id" class="min-w-0 px-3 py-2.5"
              :class="{ 'bg-primary-50': selectingPayment && paymentIds.includes(item.id) }">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <label v-if="selectingPayment && canSelectPayment" class="grid min-h-11 w-11 shrink-0 cursor-pointer place-items-center rounded-lg border border-neutral-200 bg-surface">
                  <input v-model="paymentIds" type="checkbox" class="size-5"
                    :value="item.id" :disabled="busy || connectionIssue" :aria-labelledby="'pos-gastro-item-' + item.id" />
                </label>
                <div class="min-w-0 flex-1">
                  <p :id="'pos-gastro-item-' + item.id" class="break-words text-sm font-semibold">{{ item.description }}</p>
                  <p class="mt-0.5 text-xs text-neutral-600">
                    <span class="tabular-nums">{{ formatQuantity.format(Number(item.quantity)) }} {{ item.unit }} · {{ formatUnitPrice(item.unit_price, 'CZK', locale) }}</span>
                    <span v-if="Number(item.sent_quantity)" class="ms-2 text-success-800">{{ t('pos.gastro.sent_count', { count: formatQuantity.format(Number(item.sent_quantity)) }) }}</span>
                    <span v-if="item.course" class="ms-2 font-semibold text-primary-700">{{ courseLabel(item.course) }}</span>
                  </p>
                  <p v-if="item.modifiers?.length" class="mt-1 break-words text-xs font-medium text-neutral-700">{{ modifiersLabel(item.modifiers) }}</p>
                  <p v-if="item.kitchen_note" class="mt-1 break-words text-xs text-neutral-600">{{ item.kitchen_note }}</p>
                </div>
                <button v-if="canWriteTables && open && editingLine?.id !== item.id" type="button" :class="[btnOutline('neutral'), 'min-h-11 px-2.5']"
                  :aria-label="t('pos.gastro.edit_item', { name: item.description })" :disabled="busy || connectionIssue"
                  @click="editLine(item)">
                  <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
                </button>
              </div>
              <form v-if="editingLine?.id === item.id" class="mt-3 grid gap-2" @submit.prevent="saveLine()">
                <div class="grid min-w-0 grid-cols-2 gap-2 min-[640px]:grid-cols-[minmax(8rem,1fr)_6rem_minmax(0,2fr)]">
                  <label class="min-w-0 text-sm">{{ t('pos.gastro.course') }}
                    <select v-model="editCourse" :disabled="Number(item.sent_quantity) > 0" :class="[formInput, 'mt-1 min-h-11 min-w-0']">
                      <option value="">{{ courseLabel('unassigned') }}</option>
                      <option v-for="course in gastroCourses" :key="course" :value="course">{{ courseLabel(course) }}</option>
                    </select>
                  </label>
                  <label class="min-w-0 text-sm">{{ t('pos.gastro.quantity') }}
                    <input v-model="editQuantity" inputmode="decimal" :class="[formInput, 'mt-1 min-h-11']" />
                  </label>
                  <label class="col-span-2 min-w-0 text-sm min-[640px]:col-span-1">{{ t('pos.gastro.kitchen_note') }}
                    <input v-model="editNote" maxlength="240" :disabled="Number(item.sent_quantity) > 0" :class="[formInput, 'mt-1 min-h-11']" />
                  </label>
                </div>
                <fieldset v-if="Number(item.sent_quantity) === 0" class="min-w-0">
                  <legend class="mb-1 text-sm font-medium">{{ t('pos.gastro.quick_modifiers') }}</legend>
                  <div class="flex flex-wrap gap-1.5">
                    <button v-for="modifier in gastroModifiers" :key="modifier" type="button"
                      :class="[editModifiers.includes(modifier) ? btnFilled('primary') : btnOutline('neutral'), 'min-h-11 whitespace-normal']"
                      :aria-pressed="editModifiers.includes(modifier)" :disabled="busy || connectionIssue" @click="toggleModifier(modifier)">
                      {{ t('pos.gastro.modifiers.' + modifier) }}
                    </button>
                  </div>
                </fieldset>
                <div class="flex flex-wrap gap-2">
                  <button type="submit" :class="[btnFilled('primary'), 'min-h-11']" :disabled="busy || connectionIssue || !editQuantityValid">
                    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
                    {{ t('common.save') }}
                  </button>
                  <button v-if="Number(item.sent_quantity) === 0" type="button" :class="[btnOutline('danger'), 'min-h-11']" :disabled="busy || connectionIssue" @click="saveLine(true)">
                    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                    {{ t('pos.gastro.remove') }}
                  </button>
                  <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy" @click="editingLine = undefined">{{ t('common.cancel') }}</button>
                </div>
              </form>
            </li>
          </ul>
          <div v-if="canWriteTables" class="flex flex-wrap gap-2">
            <select v-if="open && unsentCourseOptions.length > 1" v-model="sendCourse" :class="[formControl, 'min-h-11 w-auto max-w-full']"
              :aria-label="t('pos.gastro.course_to_send')" :disabled="busy || connectionIssue">
              <option value="">{{ t('pos.gastro.all_courses') }}</option>
              <option v-for="course in unsentCourseOptions" :key="course" :value="course">{{ courseLabel(course) }}</option>
            </select>
            <button v-if="open && unsentItems.length" type="button" :class="[btnFilled('primary'), 'min-h-11']" :disabled="busy || connectionIssue" @click="command('send')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.send" /></svg>
              {{ t('pos.gastro.send') }}
            </button>
            <button v-if="open && order.items.length" type="button" :class="[btnOutline('success'), 'min-h-11']" :disabled="busy || connectionIssue" @click="command('ready')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t('pos.gastro.prepare') }}
            </button>
            <button v-if="order.status === 'ready' && canCheckout && !selectingPayment" type="button" :class="[btnFilled('success'), 'min-h-11']"
              :disabled="busy || connectionIssue || draft.length > 0" @click="emit('checkout', order, table)">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
              {{ t('pos.gastro.checkout') }}
            </button>
            <button v-if="selectingPayment && canSelectPayment" type="button" :class="[btnFilled('success'), 'min-h-11']"
              :disabled="busy || connectionIssue || draft.length > 0 || !validPaymentSelection" @click="emit('checkout', order, table, [...paymentIds])">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
              {{ t('pos.gastro.checkout_selected', { count: paymentIds.length }) }}
            </button>
            <button v-if="canSelectPayment" type="button" :class="[btnOutline('neutral'), 'min-h-11']"
              :disabled="busy || connectionIssue || draft.length > 0" :aria-pressed="selectingPayment" @click="choosePaymentItems">
              {{ selectingPayment ? t('common.cancel') : t('pos.gastro.checkout_select') }}
            </button>
            <p v-if="order.status === 'ready' && canCheckout && draft.length" class="basis-full text-xs text-neutral-600">
              {{ t('pos.gastro.checkout_cart_not_empty') }}
            </p>
            <button v-if="order.status === 'ready' && !selectingPayment" type="button" :class="[btnOutline('primary'), 'min-h-11']" :disabled="busy || connectionIssue" @click="command('reopen')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
              {{ t('pos.gastro.reopen') }}
            </button>
            <button v-if="open && !order.items.length" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy || connectionIssue" @click="command('cancel')">
              {{ t('pos.gastro.release_table') }}
            </button>
            <button v-if="open" type="button" :class="[btnOutline('neutral'), 'min-h-11']"
              :aria-expanded="expandedLines" :disabled="busy" @click="expandedLines = !expandedLines">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.list" /></svg>
              {{ t('pos.gastro.transfer_controls') }}
            </button>
          </div>
          <form v-if="canWriteTables && open && expandedLines" class="grid gap-3 rounded-lg border border-neutral-200 p-3" @submit.prevent="transfer">
            <div class="grid gap-2 min-[540px]:grid-cols-2">
              <label class="min-w-0 text-sm">{{ t('pos.gastro.transfer_controls') }}
                <select v-model="transferMode" :class="[formInput, 'mt-1 min-h-11']" :disabled="busy">
                  <option value="move">{{ t('pos.gastro.move') }}</option>
                  <option value="merge">{{ t('pos.gastro.merge') }}</option>
                  <option value="split">{{ t('pos.gastro.split') }}</option>
                </select>
              </label>
              <label class="min-w-0 text-sm">{{ t('pos.gastro.target') }}
                <select v-model="targetTable" :class="[formInput, 'mt-1 min-h-11']" :disabled="busy">
                  <option :value="undefined" disabled>{{ t('pos.gastro.choose_table') }}</option>
                  <option v-for="target in transferTargets" :key="target.id" :value="target.id">{{ target.zone }} · {{ target.label }}</option>
                </select>
              </label>
            </div>
            <fieldset v-if="transferMode === 'split'" class="min-w-0">
              <legend class="text-sm font-semibold">{{ t('pos.gastro.split_items') }}</legend>
              <label v-for="item in order.items.filter(line => Number(line.sent_quantity) === 0)" :key="item.id"
                class="flex min-h-11 items-center gap-2 break-words text-sm">
                <input v-model="splitIds" type="checkbox" class="size-4 shrink-0" :value="item.id" :disabled="busy" />
                <span class="min-w-0">{{ item.description }}</span>
              </label>
            </fieldset>
            <button type="submit" :class="[btnFilled('primary'), 'min-h-11 justify-self-start']"
              :disabled="busy || connectionIssue || !targetTable || (transferMode === 'split' && (!splitIds.length || splitIds.length === order.items.length))">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t('common.confirm') }}
            </button>
          </form>
        </div>

        <template v-else>
          <button v-if="canCreateTables" type="button" :class="[btnOutline('primary'), 'min-h-11 justify-self-start']"
            :disabled="busy" :aria-expanded="showTableForm" @click="showTableForm = !showTableForm">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('pos.gastro.add_table') }}
          </button>
          <form v-if="showTableForm && canCreateTables" class="grid min-w-0 items-end gap-3 rounded-lg border border-neutral-200 p-3 min-[580px]:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]" @submit.prevent="addTable">
            <label class="min-w-0 text-sm">{{ t('pos.gastro.zone') }}
              <input v-model="zone" :class="[formInput, 'mt-1 min-h-11']" maxlength="60" required />
            </label>
            <label class="min-w-0 text-sm">{{ t('pos.gastro.table_name') }}
              <input v-model="label" :class="[formInput, 'mt-1 min-h-11']" maxlength="60" required />
            </label>
            <button type="submit" :class="[btnFilled('primary'), 'min-h-11 justify-self-start']" :disabled="busy || connectionIssue || !zone.trim() || !label.trim()">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('pos.gastro.add_table') }}
            </button>
          </form>
          <p v-if="!loading && !tables.length" class="text-sm text-neutral-600">{{ t('pos.gastro.no_tables') }}</p>
          <section v-for="[area, entries] in zoneGroups" :key="area" class="space-y-2">
            <h3 class="break-words font-bold">{{ area }}</h3>
            <div class="grid grid-cols-2 gap-2 min-[520px]:grid-cols-3">
              <button v-for="entry in entries" :id="`pos-gastro-table-${entry.id}`" :key="entry.id" type="button" :disabled="busy || connectionIssue || (!entry.order_id && !canWriteTables)"
                class="min-h-[4.25rem] min-w-0 rounded-lg border p-2 text-left disabled:opacity-50"
                :class="[entry.order_id ? 'border-primary-200 bg-primary-50 text-primary-800 hover:bg-primary-100' : 'border-neutral-200 bg-surface text-neutral-800 hover:bg-neutral-50',
                  entry.id === reservationTable && 'ring-2 ring-primary-500']"
                @click="choose(entry)">
                <span class="block break-words text-sm font-bold">{{ entry.label }}</span>
                <span class="mt-1 block text-xs">{{ entry.order_status === 'ready' ? t('pos.gastro.ready_status') : entry.order_id
                  ? t('pos.gastro.lines', { count: entry.item_count }) : t('pos.gastro.free') }}</span>
                <span v-if="entry.guest_pending_count" class="mt-1 inline-block rounded-md bg-warning-100 px-1.5 py-0.5 text-xs font-semibold text-warning-900">
                  {{ t('pos.guest.staff.pending', { count: entry.guest_pending_count }) }}
                </span>
              </button>
            </div>
          </section>
        </template>
      </template>

      <PosReservations v-else-if="panel === 'reservations' && canReadTables" :supplier-id="supplierId"
        :tables="tables" :can-write="canWriteTables" :connected="!connectionIssue" :initial-day="reservationDay"
        @table="showReservationTable" @busy="busy = $event" @day="reservationDay = $event" />

      <template v-else>
        <div v-if="canReadKitchen" class="space-y-2">
          <div class="flex flex-wrap gap-2">
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="emit('openPickup')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="M4 5h16v11H4zM8 20h8m-4-4v4" />
              </svg>
              {{ t(pickupStatus === 'connected' ? 'pos.pickup.focus' : 'pos.pickup.open') }}
            </button>
            <button v-if="pickupStatus !== 'closed' && pickupStatus !== 'blocked'" type="button"
              :class="[btnOutline('neutral'), 'min-h-11']" @click="emit('closePickup')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="m6 6 12 12M18 6 6 18" />
              </svg>
              {{ t('pos.pickup.close') }}
            </button>
          </div>
          <p v-if="pickupStatus === 'blocked'" role="alert" class="text-sm text-warning-800">{{ t('pos.pickup.blocked') }}</p>
          <p v-else-if="pickupStatus === 'disconnected'" role="status" class="text-sm text-warning-800">{{ t('pos.display_disconnected') }}</p>
        </div>
        <p v-if="!loading && !tickets.length" class="rounded-lg border border-dashed border-neutral-300 p-3 text-sm text-neutral-600">{{ t('pos.gastro.no_tickets') }}</p>
        <div class="grid gap-3 min-[580px]:grid-cols-2">
          <section v-for="ticket in tickets" :key="ticket.id" class="min-w-0 space-y-3 rounded-xl border border-warning-200 bg-warning-50 p-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h3 class="min-w-0 break-words font-bold text-warning-900">{{ ticket.zone }} · {{ ticket.label }}</h3>
              <span class="text-xs tabular-nums text-warning-800">{{ ticket.sent_at.slice(11, 16) }} · {{ t(ticket.order_mode === 'here' ? 'pos.gastro.here' : 'pos.gastro.takeaway') }}</span>
            </div>
            <p class="text-sm font-bold tabular-nums text-warning-900">{{ t('pos.pickup.ticket_number', { number: ticket.id }) }}</p>
            <ul class="divide-y divide-warning-200">
              <li v-for="(item, idx) in ticket.items" :key="idx" class="break-words py-2 text-sm">
                <strong class="mr-1 tabular-nums">{{ formatQuantity.format(Number(item.quantity)) }} {{ item.unit }}</strong>{{ item.description }}
                <p v-if="item.course || item.modifiers?.length" class="font-semibold text-warning-900">
                  <span v-if="item.course" class="rounded bg-warning-100 px-1.5 py-0.5">{{ courseLabel(item.course) }}</span>
                  <span v-if="item.modifiers?.length" :class="{ 'ms-2': item.course }">{{ modifiersLabel(item.modifiers) }}</span>
                </p>
                <p v-if="item.note" class="text-warning-900">{{ item.note }}</p>
              </li>
            </ul>
            <div class="flex flex-wrap gap-2">
              <button v-if="canWriteKitchen" type="button" :class="[btnFilled('success'), 'min-h-11 flex-1 justify-center whitespace-nowrap']"
                :disabled="busy || connectionIssue" @click="kitchenReady(ticket.id)">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
                {{ t('pos.gastro.ticket_done') }}
              </button>
              <button type="button" :class="[btnOutline('neutral'), 'min-h-11 justify-center whitespace-nowrap']"
                @click="printTicket(ticket)">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.printer" /></svg>
                {{ t('pos.gastro.print_ticket') }}
              </button>
            </div>
          </section>
        </div>
      </template>
    </div>
  </component>
</template>
