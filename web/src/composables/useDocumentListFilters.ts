import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { DIMENSION_FILTER_MAX_VALUES, parseDimensionValueIds } from '@/utils/dimensionFilter'
import type { DocumentListFilterParams, DocumentListInsights } from '@/api/documentList'
export type { DocumentListFilterParams, DocumentListInsights, DocumentListAmountSummary } from '@/api/documentList'

export type DocumentListAgenda = 'issued' | 'purchase' | 'cash' | 'internal' | 'bank' | 'journal'
export type DocumentFilterType = 'text' | 'date' | 'decimal'
export type DocumentFilterOp = 'eq' | 'neq' | 'lt' | 'lte' | 'gt' | 'gte' | 'empty' | 'not_empty' | 'starts' | 'contains' | 'not_starts' | 'not_contains' | 'in' | 'not_in' | 'between'
export interface DocumentFilterRule {
  field: string
  op: DocumentFilterOp
  value?: string
  values?: string[]
  compareField?: string
}
export interface DocumentFilterGroup {
  join: 'and' | 'or'
  rules: DocumentFilterRule[]
  required?: DocumentFilterRule[]
}
export type FetchDocumentListInsights = (params: DocumentListFilterParams) => Promise<DocumentListInsights | undefined>

const types = {
  number: 'text', vendor_number: 'text', order_number: 'text', partner: 'text', partner_ic: 'text', partner_dic: 'text', country: 'text',
  kind: 'text', status: 'text', source: 'text', direction: 'text',
  issued: 'date', tax: 'date', due: 'date', received: 'date', entry_date: 'date', booked: 'date', sent: 'date',
  payment_ordered: 'date', paid_on: 'date', posted_on: 'date', created: 'date',
  amount: 'decimal', base: 'decimal', vat: 'decimal', payable: 'decimal', paid: 'decimal', remaining: 'decimal', journal_amount: 'decimal',
  exchange_rate: 'decimal', currency: 'text', payment_method: 'text',
  variable_symbol: 'text', constant_symbol: 'text', specific_symbol: 'text', counterparty_account: 'text', own_account: 'text', card: 'text',
  debit_account: 'text', credit_account: 'text', dimension: 'text', project: 'text', expense_category: 'text', vat_deduction: 'text',
  description: 'text', note: 'text', created_by: 'text',
} as const
type DocumentFilterField = keyof typeof types
const fieldsByAgenda = {
  issued: ['number', 'partner', 'partner_ic', 'partner_dic', 'country', 'kind', 'status', 'issued', 'tax', 'due', 'sent', 'paid_on', 'posted_on',
    'amount', 'base', 'vat', 'payable', 'paid', 'remaining', 'currency', 'exchange_rate', 'payment_method', 'variable_symbol', 'order_number',
    'debit_account', 'credit_account', 'dimension', 'project', 'description', 'note'],
  purchase: ['number', 'vendor_number', 'partner', 'partner_ic', 'partner_dic', 'country', 'kind', 'status', 'issued', 'tax', 'due', 'received',
    'payment_ordered', 'paid_on', 'posted_on', 'amount', 'base', 'vat', 'payable', 'paid', 'remaining', 'currency', 'exchange_rate',
    'payment_method', 'variable_symbol', 'debit_account', 'credit_account', 'dimension', 'project', 'expense_category', 'vat_deduction', 'note'],
  cash: ['number', 'partner', 'partner_ic', 'kind', 'status', 'issued', 'tax', 'created', 'amount', 'debit_account', 'credit_account', 'dimension',
    'project', 'description', 'created_by'],
  internal: ['number', 'partner', 'kind', 'status', 'issued', 'entry_date', 'amount', 'debit_account', 'credit_account', 'dimension', 'description', 'note'],
  bank: ['partner', 'counterparty_account', 'direction', 'status', 'booked', 'amount', 'currency', 'variable_symbol', 'constant_symbol',
    'specific_symbol', 'own_account', 'card', 'debit_account', 'credit_account', 'dimension', 'description'],
  journal: ['number', 'vendor_number', 'partner', 'partner_ic', 'counterparty_account', 'source', 'status', 'entry_date', 'issued', 'tax', 'received',
    'due', 'paid_on', 'posted_on', 'created', 'journal_amount', 'variable_symbol', 'debit_account', 'credit_account', 'dimension', 'description', 'created_by'],
} as const satisfies Record<DocumentListAgenda, readonly DocumentFilterField[]>

const fieldGroups = {
  document: ['number', 'vendor_number', 'order_number', 'kind', 'status', 'source', 'direction', 'description', 'note', 'created_by'],
  partner: ['partner', 'partner_ic', 'partner_dic', 'country', 'counterparty_account'],
  accounting: ['debit_account', 'credit_account', 'dimension', 'project', 'expense_category', 'vat_deduction'],
  dates: ['issued', 'tax', 'due', 'received', 'entry_date', 'booked', 'sent', 'payment_ordered', 'paid_on', 'posted_on', 'created'],
  amounts: ['amount', 'journal_amount', 'base', 'vat', 'payable', 'paid', 'remaining', 'currency', 'exchange_rate'],
  payment: ['payment_method', 'variable_symbol', 'constant_symbol', 'specific_symbol', 'own_account', 'card'],
} as const satisfies Record<string, readonly DocumentFilterField[]>
export function documentListFilterGroups(fields: readonly string[]): { key: keyof typeof fieldGroups, fields: string[] }[] {
  return (Object.keys(fieldGroups) as (keyof typeof fieldGroups)[])
    .map(key => ({ key, fields: fieldGroups[key].filter(field => fields.includes(field)) as string[] }))
    .filter(group => group.fields.length > 0)
}

// Pole, která server dohledává v jiných tabulkách (doklad jich může mít víc), s jiným sloupcem porovnat nejde.
const postingFields = ['debit_account', 'credit_account', 'dimension']
const journalSourceFields = ['tax', 'received', 'due', 'paid_on', 'partner', 'partner_ic', 'variable_symbol', 'vendor_number', 'counterparty_account']
export function comparableDocumentFilterField(field: string, agenda: DocumentListAgenda): boolean {
  return !postingFields.includes(field) && !(agenda === 'journal' && journalSourceFields.includes(field))
}

export function defaultDocumentFilterOp(field: string): DocumentFilterOp {
  if (field === 'debit_account' || field === 'credit_account') return 'starts'
  return field === 'dimension' ? 'contains' : 'eq'
}

export const documentListFilterOperators: Record<DocumentFilterType, readonly DocumentFilterOp[]> = {
  text: ['eq', 'neq', 'starts', 'not_starts', 'contains', 'not_contains', 'empty', 'not_empty', 'in', 'not_in'],
  date: ['eq', 'neq', 'lt', 'lte', 'gt', 'gte', 'between', 'empty', 'not_empty', 'in', 'not_in'],
  decimal: ['eq', 'neq', 'lt', 'lte', 'gt', 'gte', 'between', 'empty', 'not_empty', 'in', 'not_in'],
}
export const documentFilterComparisons: readonly DocumentFilterOp[] = ['eq', 'neq', 'lt', 'lte', 'gt', 'gte']
export const DOCUMENT_LIST_FILTER_MAX_RULES = 8
export const DOCUMENT_LIST_FILTER_MAX_OPTIONS = 12
export const DOCUMENT_LIST_FILTER_MAX_SELECTION = 200

export function documentListFilterType(field: string): DocumentFilterType | undefined {
  return Object.prototype.hasOwnProperty.call(types, field) ? types[field as keyof typeof types] : undefined
}

export function normalizeDocumentFilterValue(type: DocumentFilterType, value: string): string {
  return type === 'decimal' ? value.trim().replace(/\s/g, '').replace(',', '.') : value.trim()
}

function validValue(type: DocumentFilterType, value: unknown): value is string {
  if (typeof value !== 'string' || value === '' || new TextEncoder().encode(value).length > 160) return false
  if (type === 'decimal') return /^-?[0-9]{1,14}(?:\.[0-9]{1,6})?$/.test(value)
  if (type === 'date') {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false
    const parsed = new Date(`${value}T00:00:00Z`)
    return Number.isFinite(parsed.valueOf()) && parsed.toISOString().slice(0, 10) === value && !value.startsWith('0000')
  }
  return true
}

export function validDocumentFilterRule(rule: unknown, agenda: DocumentListAgenda): rule is DocumentFilterRule {
  if (!rule || typeof rule !== 'object') return false
  const { field, op, compareField, values, value } = rule as Record<string, unknown>
  if (typeof field !== 'string' || !fieldsByAgenda[agenda].some(f => f === field)) return false
  const type = documentListFilterType(field)!
  if (!documentListFilterOperators[type].includes(op as DocumentFilterOp)) return false
  if (compareField !== undefined) {
    return compareField !== field && comparableDocumentFilterField(field, agenda) && comparableDocumentFilterField(compareField as string, agenda)
      && fieldsByAgenda[agenda].some(f => f === compareField)
      && documentListFilterType(compareField as string) === type && documentFilterComparisons.includes(op as DocumentFilterOp)
  }
  if (op === 'empty' || op === 'not_empty') return true
  if (op === 'in' || op === 'not_in' || op === 'between') {
    return Array.isArray(values) && values.length > 0 && values.length <= DOCUMENT_LIST_FILTER_MAX_OPTIONS
      && (op !== 'between' || values.length === 2) && values.every(v => validValue(type, v))
  }
  return validValue(type, value)
}

function emptyGroup(): DocumentFilterGroup {
  return { join: 'and', rules: [] }
}

export function decodeDocumentFilterGroup(value: unknown, agenda: DocumentListAgenda): DocumentFilterGroup {
  if (typeof value !== 'string' || value.length > 3600 || !value) return emptyGroup()
  try {
    const group = JSON.parse(value) as DocumentFilterGroup
    if (!group || !validGroup(group, agenda)) return emptyGroup()
    return group
  } catch {
    return emptyGroup()
  }
}

function validGroup(group: DocumentFilterGroup, agenda: DocumentListAgenda): boolean {
  const required = group.required ?? []
  return ['and', 'or'].includes(group.join) && Array.isArray(group.rules) && Array.isArray(required)
    && group.rules.length + required.length <= DOCUMENT_LIST_FILTER_MAX_RULES
    && [...group.rules, ...required].every(rule => validDocumentFilterRule(rule, agenda))
}

interface CompanyDimensionFilter { ids: number[], descendants: boolean }
const companyDimensions = reactive(new Map<string, CompanyDimensionFilter>())

export function useDocumentListFilters(agenda: DocumentListAgenda) {
  const auth = useAuthStore()
  const supplier = useSupplierStore()
  const storageKey = computed(() => auth.user?.id && supplier.currentSupplierId
    ? `myinvoice.document_list_dimension.${auth.user.id}.${supplier.currentSupplierId}` : '')
  const canFilterCompany = computed(() => Boolean(storageKey.value && !auth.isClientRole
    && auth.hasCommercialFeatures && auth.canRead('accounting') && supplier.currentSupplier?.dimensions_enabled))
  const dimension = computed(() => canFilterCompany.value ? companyDimensions.get(storageKey.value) : undefined)
  const group = ref<DocumentFilterGroup>(emptyGroup())
  const conditionCount = computed(() => group.value.rules.length + (group.value.required?.length ?? 0))
  const serialized = computed(() => conditionCount.value ? JSON.stringify(group.value) : '')
  const editorRequest = ref<{ field?: string } | null>(null)
  const canFilterAccounts = computed(() => !auth.isClientRole && auth.hasCommercialFeatures && auth.canRead('accounting')
    && supplier.currentSupplier?.accounting_mode === 'double_entry')
  const fields = computed<readonly string[]>(() => fieldsByAgenda[agenda].filter(field =>
    field === 'dimension' ? canFilterCompany.value : !postingFields.includes(field) || canFilterAccounts.value))

  function loadDimension(key: string) {
    if (!key) return
    try {
      const saved = JSON.parse(localStorage.getItem(key) ?? 'null') as CompanyDimensionFilter | null
      const ids = saved && Array.isArray(saved.ids) ? parseDimensionValueIds(saved.ids.join(',')) : []
      companyDimensions.set(key, { ids, descendants: saved?.descendants !== false })
    } catch { companyDimensions.delete(key) }
  }
  watch(storageKey, loadDimension, { immediate: true })
  function onStorage(event: StorageEvent) {
    if (event.key === storageKey.value) loadDimension(storageKey.value)
  }
  onMounted(() => window.addEventListener('storage', onStorage))
  onUnmounted(() => window.removeEventListener('storage', onStorage))

  function setDimension(ids: number[], descendants: boolean) {
    const key = storageKey.value
    if (!canFilterCompany.value || !key) return
    const next = { ids: ids.slice(0, DIMENSION_FILTER_MAX_VALUES), descendants }
    companyDimensions.set(key, next)
    try {
      if (next.ids.length) localStorage.setItem(key, JSON.stringify(next))
      else localStorage.removeItem(key)
    } catch { /* Předvolba zůstane aktivní v tomto okně. */ }
  }

  function apply(next: DocumentFilterGroup): boolean {
    if (!validGroup(next, agenda)
      || new TextEncoder().encode(JSON.stringify(next)).length > 3600) return false
    group.value = next
    return true
  }
  function removeRule(index: number) {
    group.value = { ...group.value, rules: group.value.rules.filter((_, i) => i !== index) }
  }
  function filterCell(field: string, value: string | number | null | undefined, exclude: boolean): boolean {
    const type = documentListFilterType(field)
    if (!type) return false
    const rule: DocumentFilterRule = value == null || value === ''
      ? { field, op: exclude ? 'not_empty' : 'empty' }
      : { field, op: exclude ? 'neq' : 'eq', value: normalizeDocumentFilterValue(type, String(value)) }
    const required = (group.value.required ?? []).filter(existing => existing.field !== field)
    return apply({ ...group.value, required: [...required, rule] })
  }
  function removeRequired(index: number) {
    group.value = { ...group.value, required: group.value.required?.filter((_, i) => i !== index) }
  }
  function setFromQuery(value: unknown) {
    const parsed = decodeDocumentFilterGroup(value, agenda)
    if (JSON.stringify(parsed) !== JSON.stringify(group.value)) group.value = parsed
  }
  function columnHasFilter(field: string) { return [...group.value.rules, ...(group.value.required ?? [])].some(rule => rule.field === field) }
  function openEditor(field?: string) { editorRequest.value = { field } }
  function closeEditor() { editorRequest.value = null }
  function queryParams(options: DocumentListFilterParams = {}): DocumentListFilterParams {
    const active = dimension.value
    return {
      ...(serialized.value ? { advanced_filter: serialized.value } : {}),
      ...(active?.ids.length ? { global_dimension_value_id: active.ids.join(','), ...(!active.descendants ? { global_dimension_descendants: '0' as const } : {}) } : {}),
      ...options,
    }
  }
  const requestKey = computed(() => JSON.stringify(queryParams()))
  return { agenda, get fields() { return fields.value }, group, conditionCount, serialized, canFilterCompany, dimension, setDimension, apply, removeRule, removeRequired, filterCell,
    setFromQuery, columnHasFilter, editorRequest, openEditor, closeEditor, queryParams, requestKey }
}
export type DocumentListFilterController = ReturnType<typeof useDocumentListFilters>
