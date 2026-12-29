<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  payrollTaxpayerDeclarationsApi,
  type DeclarationChildOrder,
  type DeclarationClaims,
  type DeclarationDisability,
  type DeclarationPerson,
  type DeclarationPreview,
  type DeclarationRequest,
} from '@/api/payrollTaxpayerDeclarations'
import { apiErrorMessage } from '@/api/errors'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formatDate } from '@/composables/useFormat'
import { useSupplierStore } from '@/stores/supplier'
import { requestSupplierId } from '@/workspace/supplierContext'
import PayrollTaxpayerDeclarationSelection from './PayrollTaxpayerDeclarationSelection.vue'

const props = defineProps<{ employeeId?: number; initialYear?: number }>()
const emit = defineEmits<{ close: [] }>()
const { t, te, locale } = useI18n()
const dialogId = useId()
const supplier = useSupplierStore()
const supplierScope = requestSupplierId()

const MAX_CHILDREN = 5
const CHILD_ORDERS = [1, 2, 3, 0] as const
const CONTROL = 'mt-1 block h-9 rounded-md border border-neutral-300 bg-surface px-2 text-sm text-neutral-900'

const bulk = computed(() => props.employeeId === undefined)
const year = ref<number | ''>(props.initialYear ?? new Date().getFullYear())
const monthFrom = ref(1)
const monthTo = ref(12)
const late = ref(false)
const months = computed(() => {
  const format = new Intl.DateTimeFormat(locale.value, { month: 'long', timeZone: 'UTC' })
  return Array.from({ length: 12 }, (_, index) => ({
    value: index + 1,
    label: format.format(Date.UTC(2026, index, 1)),
  }))
})
const selected = ref(new Map<number, string>())
const employeeIds = computed(() => props.employeeId === undefined ? [...selected.value.keys()] : [props.employeeId])
const validPeriod = computed(() => typeof year.value === 'number' && Number.isInteger(year.value)
  && year.value >= 1900 && year.value <= 9999 && monthFrom.value <= monthTo.value)
const preview = ref<DeclarationPreview | null>(null)
const confirmedPreview = ref<DeclarationPreview | null>(null)
const visiblePreview = computed(() => confirmedPreview.value ?? preview.value)
const loading = ref(false)
const downloading = ref(false)
const busy = computed(() => loading.value || downloading.value)
const error = ref('')
let request: AbortController | null = null

const person = computed(() => bulk.value ? null : preview.value?.items[0] ?? null)
const claimWarnings = computed(() => (confirmedPreview.value?.items[0]?.warnings ?? [])
  .filter(code => !person.value?.warnings.includes(code)))
const basic = ref(false)
const student = ref(false)
const disability = ref<DeclarationDisability>('none')
const ztpP = ref(false)
const childOrders = ref<Record<number, DeclarationChildOrder | ''>>({})
const childrenCount = computed(() => Object.values(childOrders.value).filter(order => typeof order === 'number').length)
const pendingClaims = computed<DeclarationClaims | null>(() => {
  if (!person.value) return null
  const children = person.value.children.flatMap(child => {
    const order = childOrders.value[child.id]
    return typeof order === 'number' ? [{ id: child.id, order }] : []
  })
  const studentSelected = preview.value?.pattern === 28 && student.value
  if (!basic.value && !studentSelected && disability.value === 'none' && !ztpP.value && children.length === 0) return null
  return {
    basic: basic.value,
    disability: disability.value,
    ztp_p: ztpP.value,
    children,
    ...(studentSelected ? { student: true } : {}),
  }
})
const childrenValid = computed(() => {
  const children = pendingClaims.value?.children ?? []
  return children.length === 0 || children.some(child => child.order > 0)
})

const details = computed(() => {
  const item = visiblePreview.value?.items[0]
  if (!item) return []
  const fields: [string, string][] = [
    ['birth_number', item.birth_number],
    ['address', item.address],
    ['postal_code', item.postal_code],
  ]
  const pattern = visiblePreview.value?.pattern
  if (item.birth_date && ((pattern === 28 && !item.birth_number) || (pattern === 27 && item.nonresident))) {
    fields.splice(1, 0, ['birth_date', formatDate(item.birth_date)])
  }
  if (item.nonresident) {
    if (pattern === 28) fields.push(['foreign_address', item.foreign_address])
    fields.push(
      ['tax_country', item.tax_country],
      ['tax_id', item.tax_id],
      ['document_number', item.document_number],
      ['document_type', item.document_type],
      ['document_country', item.document_country],
    )
  }
  return fields.filter(([, value]) => value)
})

function name(firstName: string, lastName: string, id: number): string {
  return `${firstName} ${lastName}`.trim() || t('payroll.taxpayer_declaration.person_fallback', { id })
}

function personName(item: DeclarationPerson): string {
  return name(item.first_name, item.last_name, item.employee_id)
}

function warningLabel(code: string): string {
  const key = `payroll.taxpayer_declaration.warnings.${code}`
  return te(key) ? t(key) : t('payroll.taxpayer_declaration.warnings.unknown')
}

function blockedOrder(id: number, order: DeclarationChildOrder): boolean {
  if (childOrders.value[id] === order) return false
  if (typeof childOrders.value[id] !== 'number' && childrenCount.value >= MAX_CHILDREN) return true
  return (order === 1 || order === 2) && Object.values(childOrders.value).includes(order)
}

function childIdentifier(childId: number): string {
  const child = confirmedPreview.value?.items[0]?.children.find(item => item.id === childId)
  if (!child) return ''
  const identifier = child.birth_number || (preview.value?.pattern === 28 && child.birth_date ? formatDate(child.birth_date) : '')
  const claimed = Number(childOrders.value[childId]) > 0
  return [
    identifier,
    claimed && child.ztp_p && 'ZTP/P',
    claimed && child.adult_eligible && t('payroll.taxpayer_declaration.adult_child'),
  ].filter(Boolean).join(' · ')
}

function cancelRequest() {
  request?.abort()
  request = null
  loading.value = false
  downloading.value = false
}

function close() {
  clearPreview()
  emit('close')
}

function scopeChanged(): boolean {
  return requestSupplierId() !== supplierScope
}

function closeIfScopeChanged() {
  if (scopeChanged()) close()
}

function clearPreview() {
  cancelRequest()
  preview.value = null
  confirmedPreview.value = null
  basic.value = false
  student.value = false
  disability.value = 'none'
  ztpP.value = false
  childOrders.value = {}
  error.value = ''
}

watch([year, monthFrom, monthTo, late, employeeIds], clearPreview, { flush: 'sync' })
watch(() => supplier.currentSupplierId, close, { flush: 'sync' })
watch(pendingClaims, () => {
  if (preview.value) cancelRequest()
  confirmedPreview.value = null
  error.value = ''
}, { flush: 'sync' })

function payload(claims: DeclarationClaims | null): DeclarationRequest {
  return {
    employee_ids: employeeIds.value,
    year: Number(year.value),
    month_from: monthFrom.value,
    month_to: monthTo.value,
    ...(late.value ? { late_declaration: true as const } : {}),
    ...(claims && props.employeeId !== undefined ? { claims: [{ employee_id: props.employeeId, ...claims }] } : {}),
  }
}

async function loadPreview(claims: DeclarationClaims | null = null) {
  if (scopeChanged()) return close()
  if (!validPeriod.value || employeeIds.value.length === 0 || busy.value || !childrenValid.value) return
  const controller = new AbortController()
  request = controller
  loading.value = true
  error.value = ''
  try {
    const result = await payrollTaxpayerDeclarationsApi.preview(payload(claims), controller.signal)
    if (request !== controller) return
    if (scopeChanged()) return close()
    if (claims) confirmedPreview.value = result
    else {
      childOrders.value = Object.fromEntries((result.items[0]?.children ?? []).map(child => [child.id, '' as const]))
      preview.value = result
    }
  } catch (reason) {
    if (request === controller) error.value = apiErrorMessage(reason, t('payroll.taxpayer_declaration.preview_failed'))
  } finally {
    if (request === controller) {
      loading.value = false
      request = null
    }
  }
}

async function download() {
  if (scopeChanged()) return close()
  if (!preview.value || busy.value || (pendingClaims.value && !confirmedPreview.value)) return
  const controller = new AbortController()
  request = controller
  downloading.value = true
  error.value = ''
  try {
    await payrollTaxpayerDeclarationsApi.download(bulk.value ? 'zip' : 'pdf', payload(pendingClaims.value), controller.signal)
  } catch (reason) {
    if (request === controller) error.value = apiErrorMessage(reason, t('payroll.taxpayer_declaration.download_failed'))
  } finally {
    if (request === controller) {
      downloading.value = false
      request = null
    }
  }
}

onMounted(() => {
  window.addEventListener('storage', closeIfScopeChanged)
  if (!bulk.value) void loadPreview()
})
onBeforeUnmount(() => {
  window.removeEventListener('storage', closeIfScopeChanged)
  cancelRequest()
})
</script>

<template>
  <Modal
    :title="bulk ? t('payroll.taxpayer_declaration.open_zip') : t('payroll.taxpayer_declaration.title')"
    width-class="max-w-3xl"
    @close="close"
  >
    <div class="space-y-4" data-test="taxpayer-declaration-dialog" :aria-busy="busy">
      <p class="text-sm text-neutral-700">
        {{ bulk ? t('payroll.taxpayer_declaration.bulk_intro') : t('payroll.taxpayer_declaration.intro') }}
      </p>
      <fieldset :disabled="busy" class="min-w-0">
        <div class="flex flex-wrap items-end gap-3">
          <label class="text-sm font-medium text-neutral-700">
            {{ t('payroll.declaration_sign_bulk.year') }}
            <input v-model.number="year" type="number" min="1900" max="9999" class="w-28" :class="CONTROL" data-test="taxpayer-declaration-year">
          </label>
          <label class="text-sm font-medium text-neutral-700">
            {{ t('payroll.taxpayer_declaration.month_from') }}
            <select v-model="monthFrom" :class="CONTROL" data-test="taxpayer-declaration-month-from">
              <option v-for="month in months" :key="month.value" :value="month.value">{{ month.label }}</option>
            </select>
          </label>
          <label class="text-sm font-medium text-neutral-700">
            {{ t('payroll.taxpayer_declaration.month_to') }}
            <select v-model="monthTo" :class="CONTROL" data-test="taxpayer-declaration-month-to">
              <option v-for="month in months" :key="month.value" :value="month.value">{{ month.label }}</option>
            </select>
          </label>
        </div>
        <p class="mt-1 text-xs text-neutral-500">{{ t('payroll.taxpayer_declaration.year_hint') }}</p>
        <p v-if="!validPeriod" role="alert" class="mt-2 text-sm text-danger-700">{{ t('payroll.taxpayer_declaration.invalid_period') }}</p>
        <label class="mt-3 flex items-start gap-2 text-sm text-neutral-700">
          <input v-model="late" type="checkbox" class="mt-0.5 rounded border-neutral-300 text-payroll-600" data-test="taxpayer-declaration-late">
          {{ t('payroll.taxpayer_declaration.late') }}
        </label>
        <p class="mt-1 text-xs text-neutral-500">{{ t('payroll.taxpayer_declaration.late_hint') }}</p>
        <PayrollTaxpayerDeclarationSelection v-if="bulk" v-show="!preview" v-model="selected" class="mt-4" />
      </fieldset>

      <template v-if="visiblePreview">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <p class="text-sm font-medium text-neutral-800" data-test="taxpayer-declaration-pattern">
            {{ t('payroll.taxpayer_declaration.pattern', { number: visiblePreview.pattern }) }}
          </p>
          <button v-if="bulk" type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="busy" @click="clearPreview">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
            {{ t('payroll.taxpayer_declaration.edit_selection') }}
          </button>
        </div>
        <div v-if="visiblePreview.items[0]" class="rounded-lg border border-neutral-200 bg-neutral-50 p-3 text-sm text-neutral-700">
          <p class="font-semibold text-neutral-900">{{ t('payroll.taxpayer_declaration.employer') }}</p>
          <p>{{ visiblePreview.items[0].employer_name }}</p>
          <p>{{ visiblePreview.items[0].employer_address }}</p>
        </div>
        <ul class="divide-y divide-neutral-200 rounded-lg border border-neutral-200" data-test="taxpayer-declaration-preview-people">
          <li v-for="item in visiblePreview.items" :key="item.employee_id" class="space-y-2 p-3 text-sm">
            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
              <p class="font-semibold text-neutral-900">{{ personName(item) }}</p>
              <p v-if="item.effective_on" class="text-neutral-600">{{ t('payroll.taxpayer_declaration.effective_on', { date: formatDate(item.effective_on) }) }}</p>
            </div>
            <dl v-if="!bulk" class="grid gap-2 sm:grid-cols-2">
              <div v-for="[key, value] in details" :key="key">
                <dt class="text-xs text-neutral-600">{{ t(`payroll.taxpayer_declaration.details.${key}`) }}</dt>
                <dd class="break-words text-neutral-900">{{ value }}</dd>
              </div>
            </dl>
            <ul v-if="item.warnings.length > claimWarnings.length" class="space-y-1 rounded-md bg-warning-50 p-2 text-warning-800" :data-test="`taxpayer-declaration-warnings-${item.employee_id}`">
              <li v-for="code in item.warnings.filter(value => !claimWarnings.includes(value))" :key="code" class="flex items-start gap-1.5">
                <svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.bell" /></svg>
                {{ warningLabel(code) }}
              </li>
            </ul>
          </li>
        </ul>
      </template>

      <fieldset v-if="person" :disabled="busy" class="min-w-0 space-y-3 rounded-lg border border-neutral-200 p-3 text-sm">
        <legend class="px-1 font-semibold text-neutral-900">{{ t('payroll.taxpayer_declaration.claims_title') }}</legend>
        <p class="text-neutral-600">{{ t('payroll.taxpayer_declaration.claims_hint') }}</p>
        <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
          <label class="inline-flex items-center gap-2">
            <input v-model="basic" type="checkbox" class="rounded border-neutral-300 text-payroll-600" data-test="taxpayer-declaration-basic">
            {{ t('payroll.taxpayer_declaration.basic') }}
          </label>
          <label class="inline-flex items-center gap-2">
            <input v-model="ztpP" type="checkbox" class="rounded border-neutral-300 text-payroll-600" data-test="taxpayer-declaration-ztp-p">
            {{ t('payroll.taxpayer_declaration.ztp_p') }}
          </label>
          <label v-if="preview?.pattern === 28" class="inline-flex items-center gap-2">
            <input v-model="student" type="checkbox" class="rounded border-neutral-300 text-payroll-600" data-test="taxpayer-declaration-student">
            {{ t('payroll.taxpayer_declaration.student') }}
          </label>
        </div>
        <label class="block font-medium text-neutral-700">
          {{ t('payroll.taxpayer_declaration.disability_title') }}
          <select v-model="disability" :class="CONTROL" class="max-w-full" data-test="taxpayer-declaration-disability">
            <option value="none">{{ t('payroll.taxpayer_declaration.omit') }}</option>
            <option value="first_second">{{ t('payroll.taxpayer_declaration.disability_first_second') }}</option>
            <option value="third">{{ t('payroll.taxpayer_declaration.disability_third') }}</option>
          </select>
        </label>

        <div v-if="person.children.length" class="space-y-2 border-t border-neutral-200 pt-3">
          <p class="font-semibold text-neutral-900">{{ t('payroll.taxpayer_declaration.children_title') }}</p>
          <p class="text-neutral-600">{{ t('payroll.taxpayer_declaration.children_hint', { limit: MAX_CHILDREN }) }}</p>
          <ul class="divide-y divide-neutral-200 rounded-lg border border-neutral-200">
            <li v-for="child in person.children" :key="child.id" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
              <label :for="`${dialogId}-child-${child.id}`" class="min-w-0 break-words">
                {{ name(child.first_name, child.last_name, child.id) }}
                <span v-if="childIdentifier(child.id)" class="block text-xs text-neutral-600">{{ childIdentifier(child.id) }}</span>
              </label>
              <select
                :id="`${dialogId}-child-${child.id}`"
                v-model="childOrders[child.id]"
                :class="CONTROL"
                class="max-w-full"
                :data-test="`taxpayer-declaration-child-order-${child.id}`"
              >
                <option value="">{{ t('payroll.taxpayer_declaration.omit') }}</option>
                <option v-for="order in CHILD_ORDERS" :key="order" :value="order" :disabled="blockedOrder(child.id, order)">
                  {{ t(`payroll.taxpayer_declaration.child_order.${order}`) }}
                </option>
              </select>
            </li>
          </ul>
          <p v-if="!childrenValid" role="alert" class="text-danger-700">{{ t('payroll.taxpayer_declaration.children_order_required') }}</p>
          <p v-if="pendingClaims?.children.length" class="text-neutral-600">{{ t('payroll.taxpayer_declaration.children_page_two') }}</p>
        </div>
        <ul v-if="claimWarnings.length" class="space-y-1 rounded-md bg-warning-50 p-2 text-warning-800" data-test="taxpayer-declaration-claim-warnings">
          <li v-for="code in claimWarnings" :key="code" class="flex items-start gap-1.5">
            <svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.bell" /></svg>
            {{ warningLabel(code) }}
          </li>
        </ul>
        <p v-if="confirmedPreview" role="status" class="rounded-md bg-success-50 p-2 text-success-800" data-test="taxpayer-declaration-claims-confirmed">
          {{ t('payroll.taxpayer_declaration.claims_confirmed', { year: confirmedPreview.year }) }}
        </p>
      </fieldset>

      <p v-if="busy" role="status" class="text-sm text-neutral-600">
        {{ downloading ? t('payroll.taxpayer_declaration.downloading') : t('common.loading') }}
      </p>
      <p v-if="error" role="alert" class="rounded-md bg-danger-50 p-2 text-sm text-danger-700" data-test="taxpayer-declaration-error">{{ error }}</p>
    </div>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="close">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.close') }}
        </button>
        <button
          v-if="!preview"
          type="button"
          class="whitespace-nowrap"
          :class="btnFilled('primary')"
          :disabled="busy || !validPeriod || employeeIds.length === 0"
          data-test="taxpayer-declaration-preview"
          @click="loadPreview()"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.eye" /></svg>
          {{ t('payroll.taxpayer_declaration.preview') }}
        </button>
        <button
          v-else-if="pendingClaims && !confirmedPreview"
          type="button"
          class="whitespace-nowrap"
          :class="btnFilled('primary')"
          :disabled="busy || !childrenValid"
          data-test="taxpayer-declaration-confirm-claims"
          @click="loadPreview(pendingClaims)"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('payroll.taxpayer_declaration.confirm_claims', { year }) }}
        </button>
        <button
          v-else
          type="button"
          class="whitespace-nowrap"
          :class="btnFilled('primary')"
          :disabled="busy"
          data-test="taxpayer-declaration-download"
          @click="download"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
          {{ bulk ? t('payroll.taxpayer_declaration.download_zip') : t('payroll.taxpayer_declaration.download_pdf') }}
        </button>
      </div>
    </template>
  </Modal>
</template>
