<script setup lang="ts">
import { computed, nextTick, onActivated, onBeforeUnmount, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import {
  purchaseApprovalWorkflowApi,
  type ApprovalDelegation,
  type ApprovalRule,
  type ApprovalSettingsRevision,
  type ApprovalStep,
  type PurchaseApprovalWorkflowInput,
  type PurchaseApprovalWorkflowSettings,
} from '@/api/purchaseApprovalWorkflow'
import PurchaseApprovalRuleEditor from './PurchaseApprovalRuleEditor.vue'
import {
  MAX_WORKFLOW_TEMPLATE_BYTES,
  exportApprovalTemplate,
  instantiateApprovalTemplate,
  parseApprovalTemplate,
} from './purchaseApprovalTemplate'
import PurchaseIntakeAiSettings from './PurchaseIntakeAiSettings.vue'
import ProcurementSettings from './ProcurementSettings.vue'
import PurchaseApprovalStepsEditor from './PurchaseApprovalStepsEditor.vue'
import PurchaseApprovalWorkflowSimulation from './PurchaseApprovalWorkflowSimulation.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { formatDateTime, formatMoney } from '@/composables/useFormat'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { useDemoMode } from '@/composables/useDemoMode'
import { usePurchaseApprovalCount } from '@/composables/usePurchaseApprovalCount'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { appIsoDate } from '@/utils/date'

const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const supplier = useSupplierStore()
const { blockDemoMutation } = useDemoMode()
const count = usePurchaseApprovalCount()

const settings = ref<PurchaseApprovalWorkflowSettings | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const validationError = ref('')
const openRuleIds = ref(new Set<number>())
let requestVersion = 0
let loadedInput = ''
const preparing = ref(false)
const tabs = ['overview', 'rules', 'people', 'delegations', 'simulate', 'history'] as const
const tab = ref<typeof tabs[number]>('overview')
const tabsId = useId()
const confirmation = ref<'activate' | 'deactivate' | null>(null)
const history = ref<ApprovalSettingsRevision[]>([])
const historyError = ref('')
const historyLoading = ref(false)
const templateFileInput = ref<HTMLInputElement | null>(null)
const templateFileError = ref('')
const templateBindings = ref(new Map<number, { scope: 'invoice' | 'dimension_value' | 'dimension_type'; requires_vendor: boolean }>())
const managedEditor = computed(() => preparing.value || settings.value?.managed === true)
const draftPayload = computed(() => settings.value && input(settings.value, true))
const companyRules = computed(() => settings.value?.rules ?? [])
const ownerless = computed(() => (settings.value?.dimension_values ?? []).filter(dimension =>
  dimension.owner_user_id === null && companyRules.value.some(rule =>
    (rule.dimension_value_id === dimension.id || (dimension.type_id != null && rule.dimension_type_id === dimension.type_id))
      && rule.steps.some(step => step.approvers.some(person => person.kind === 'dimension_owner')),
  ),
))
const delegationConflicts = computed(() => {
  const delegations = settings.value?.delegations ?? []
  const conflicts = new Set<number>()
  for (const [index, current] of delegations.entries()) {
    if (!validDelegation(current)) continue
    for (const [otherIndex, other] of delegations.slice(0, index).entries()) {
      if (current.user_id === other.user_id && validDelegation(other)
        && current.from <= other.to && current.to >= other.from) {
        conflicts.add(index)
        conflicts.add(otherIndex)
      }
    }
  }
  return conflicts
})
const dimensionType = ref<number | null>(null)
const templateKinds = ['inherit', 'team', 'limit', 'dimensions'] as const
const template = ref<typeof templateKinds[number]>('inherit')
const limit = ref<number | ''>('')

const canReadInvoices = computed(() => auth.canRead('purchase_invoices'))
const canWrite = computed(() => !auth.isClientRole && auth.canWrite('settings.company.write'))
const labelClass = 'grid min-w-0 content-start gap-1 text-sm font-medium text-neutral-700'
const fieldClass = 'w-full min-w-0 h-9 rounded-md border border-neutral-300 bg-surface px-2 text-sm'

function input(model: PurchaseApprovalWorkflowSettings, managed = model.managed): PurchaseApprovalWorkflowInput {
  const { enabled, revision, rules, groups, delegations } = model
  const base = { enabled, revision, rules, groups, delegations }
  const { hold_payment, accountant_review, exclude_self, fallback_steps, credit_note_amount } = model
  const { procurement_review, procurement_budget_czk, procurement_qty_tolerance, procurement_price_tolerance } = model
  return managed === undefined ? base : {
    ...base, managed, batch_limit_czk: model.batch_limit_czk, hold_payment, accountant_review, exclude_self, fallback_steps, credit_note_amount,
    procurement_review, procurement_budget_czk, procurement_qty_tolerance, procurement_price_tolerance,
  }
}

function remember(data: PurchaseApprovalWorkflowSettings) {
  settings.value = data
  loadedInput = JSON.stringify(input(data))
}

function beginPreparation() {
  preparing.value = true
  tab.value = 'overview'
  template.value = 'inherit'
  validationError.value = ''
}

function restoreSaved() {
  if (!settings.value || !loadedInput) return
  settings.value = { ...settings.value, ...JSON.parse(loadedInput) as PurchaseApprovalWorkflowInput }
  preparing.value = false
  templateBindings.value.clear()
  templateFileError.value = ''
  validationError.value = ''
  openRuleIds.value.clear()
}

async function changeTab(next: typeof tabs[number]) {
  tab.value = next
  if (next !== 'history') return
  const version = requestVersion
  const companyId = supplier.currentSupplierId
  historyLoading.value = true
  historyError.value = ''
  try {
    const revisions = await purchaseApprovalWorkflowApi.history()
    if (version === requestVersion && companyId === supplier.currentSupplierId) history.value = revisions
  } catch (e) {
    if (version === requestVersion && companyId === supplier.currentSupplierId) historyError.value = apiErrorMessage(e)
  } finally {
    if (version === requestVersion) historyLoading.value = false
  }
}

function navigateTabs(event: KeyboardEvent) {
  const key = event.key
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(key)) return
  event.preventDefault()
  const index = tabs.indexOf(tab.value)
  const next = key === 'Home' ? tabs[0] : key === 'End' ? tabs[tabs.length - 1]
    : tabs[(index + (key === 'ArrowLeft' ? -1 : 1) + tabs.length) % tabs.length]
  if (!next) return
  void changeTab(next)
  void nextTick(() => document.getElementById(`${tabsId}-${next}`)?.focus())
}

function requiredBindings(rule: ApprovalRule): string[] {
  const binding = templateBindings.value.get(rule.id)
  if (!binding) return []
  const missing: string[] = []
  if (binding.scope === 'dimension_type' && rule.dimension_type_id == null) missing.push(t('flow_setup.template_bind_type'))
  if (binding.scope === 'dimension_value' && rule.dimension_value_id == null) missing.push(t('flow_setup.template_bind_value'))
  if (binding.requires_vendor && !rule.vendor_id) missing.push(t('flow_setup.template_bind_vendor'))
  return missing
}

function downloadTemplate() {
  const model = settings.value
  if (!model) return
  const exported = exportApprovalTemplate(model)
  if (!parseApprovalTemplate(JSON.stringify(exported), model.document_kinds) || model.rules.some(rule => requiredBindings(rule).length)) {
    templateFileError.value = t('flow_setup.template_export_invalid')
    return
  }
  templateFileError.value = ''
  const file = new Blob([JSON.stringify(exported, null, 2) + '\n'], { type: 'application/json' })
  const url = URL.createObjectURL(file)
  const link = document.createElement('a')
  link.href = url
  link.download = 'myucto-sablona-obehu.json'
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

async function importTemplate(event: Event) {
  const control = event.target as HTMLInputElement
  const file = control.files?.[0]
  control.value = ''
  const model = settings.value
  const version = requestVersion
  if (!file || !model || !canWrite.value) return
  try {
    const imported = file.size <= MAX_WORKFLOW_TEMPLATE_BYTES
      ? parseApprovalTemplate(await file.text(), model.document_kinds)
      : null
    if (version !== requestVersion || model !== settings.value) return
    if (!imported) {
      templateFileError.value = t('flow_setup.template_invalid_file')
      return
    }
    const proposed = instantiateApprovalTemplate(imported, generateId)
    model.rules = proposed.rules
    model.fallback_steps = proposed.fallback
    templateBindings.value = proposed.requirements
    templateFileError.value = ''
    validationError.value = ''
    openRuleIds.value = new Set(proposed.rules.slice(0, 1).map(rule => rule.id))
    void changeTab('rules')
  } catch {
    if (version === requestVersion) templateFileError.value = t('flow_setup.template_invalid_file')
  }
}

function loadRevision(revision: ApprovalSettingsRevision) {
  const model = settings.value
  const previous = revision.configuration
  if (!model || !previous?.managed) return
  const restored = JSON.parse(JSON.stringify(previous)) as PurchaseApprovalWorkflowInput
  settings.value = { ...model, ...restored, revision: model.revision, enabled: model.enabled, managed: model.managed }
  templateBindings.value.clear()
  validationError.value = ''
  openRuleIds.value.clear()
  void changeTab('rules')
}

function addFallback() {
  if (settings.value) settings.value.fallback_steps = [{ name: t('flow_setup.fallback'), mode: 'any', approvers: [{ kind: 'user' }] }]
}

function applyTemplate() {
  const model = settings.value
  if (!model || template.value === 'inherit') return
  if ((!model.fallback_steps?.length && model.groups.length >= 40) || (template.value !== 'team' && model.rules.length >= 80)) {
    validationError.value = t('flow_setup.template_capacity')
    return
  }
  if (template.value === 'limit' && (typeof limit.value !== 'number' || limit.value <= 0)) {
    validationError.value = t('flow_setup.template_amount_required')
    return
  }
  if (template.value === 'dimensions' && dimensionType.value == null) {
    validationError.value = t('flow_setup.template_dimension_required')
    return
  }
  validationError.value = ''
  const chosenTemplate = template.value
  template.value = 'inherit'
  if (!model.fallback_steps?.length) {
    const group = { id: generateId(model.groups), name: t('flow_setup.approval_team'), user_ids: [] }
    model.groups.push(group)
    model.fallback_steps = [{ name: group.name, mode: 'any', approvers: [{ kind: 'group', id: group.id }] }]
  }
  if (chosenTemplate === 'team') {
    void changeTab('people')
    return
  }
  const byLimit = chosenTemplate === 'limit'
  const name = t(byLimit ? 'flow_setup.financial_approval' : 'flow_setup.dimension_approval')
  const id = generateId(model.rules)
  const rule: ApprovalRule = {
    id, name, dimension_value_id: null, document_kind: null,
    dimension_type_id: byLimit ? null : dimensionType.value,
    min_amount_czk: byLimit ? Number(limit.value) : null,
    additional: byLimit,
    steps: [{ name, mode: 'all', approvers: [{ kind: byLimit ? 'user' : 'dimension_owner' }] }],
  }
  if (byLimit) model.rules.push(rule)
  else model.rules.unshift(rule)
  openRuleIds.value.add(id)
  void changeTab(byLimit ? 'rules' : 'people')
}

function earlierRule(rule: ApprovalRule, index: number): ApprovalRule | undefined {
  if (!managedEditor.value || rule.additional) return
  return companyRules.value.slice(0, index).find(previous =>
    !previous.additional && (previous.dimension_value_id ?? null) === (rule.dimension_value_id ?? null)
      && (previous.dimension_type_id ?? null) === (rule.dimension_type_id ?? null)
      && (!previous.document_kind || previous.document_kind === rule.document_kind)
      && (!previous.vendor_id || previous.vendor_id === rule.vendor_id)
      && (previous.min_amount_czk == null || (rule.min_amount_czk != null && previous.min_amount_czk <= rule.min_amount_czk)),
  )
}

function ruleSummary(rule: ApprovalRule): string {
  const model = settings.value
  if (!model) return ''
  const dimension = model.dimension_values.find(value => value.id === rule.dimension_value_id)
  const type = model.dimension_types?.find(value => value.id === rule.dimension_type_id)
  const scope = dimension?.name ?? type?.name ?? t('purchase_approval.workflow.whole_invoice')
  return [
    rule.additional ? t('flow_setup.additional_short') : scope,
    rule.additional && (dimension || type) ? scope : null,
    rule.document_kind === 'order' || rule.document_kind === 'contract' ? t(`procurement.kind.${rule.document_kind}`)
      : rule.document_kind ? t(`purchase_invoice.document_kind.${rule.document_kind}`) : null,
    rule.vendor_id ? t('flow_setup.vendor_condition') : null,
    rule.min_amount_czk != null ? t('flow_setup.from_amount', { amount: formatMoney(rule.min_amount_czk, 'CZK') }) : null,
  ].filter(Boolean).join(' · ')
}

function procurementSaved(value: { enabled: boolean; contracts_enabled: boolean }) {
  const current = settings.value
  if (!current) return
  const used = new Set(current.rules.map(rule => rule.document_kind))
  current.document_kinds = current.document_kinds.filter(kind => kind !== 'order' && kind !== 'contract')
  if (value.enabled || used.has('order')) current.document_kinds.push('order')
  if ((value.enabled && value.contracts_enabled) || used.has('contract')) current.document_kinds.push('contract')
}

async function load(): Promise<void> {
  const version = ++requestVersion
  const companyId = supplier.currentSupplierId
  settings.value = null
  preparing.value = false
  tab.value = 'overview'
  confirmation.value = null
  history.value = []
  historyLoading.value = false
  templateBindings.value.clear()
  templateFileError.value = ''
  dimensionType.value = null
  limit.value = ''
  validationError.value = ''
  error.value = ''
  loading.value = true
  saving.value = false
  openRuleIds.value.clear()
  try {
    const data = await purchaseApprovalWorkflowApi.get()
    if (version === requestVersion && companyId === supplier.currentSupplierId) {
      remember(data)
    }
  } catch (e) {
    if (version === requestVersion && companyId === supplier.currentSupplierId) error.value = apiErrorMessage(e)
  } finally {
    if (version === requestVersion) loading.value = false
  }
}

watch(() => supplier.currentSupplierId, () => { void load() }, { immediate: true })
onActivated(() => {
  if (loading.value || saving.value || preparing.value) return
  if (!settings.value || JSON.stringify(input(settings.value)) === loadedInput) void load()
})
onBeforeUnmount(() => { requestVersion++ })

function generateId(collection: readonly { id: number }[]): number {
  const random = new Uint32Array(1)
  let id: number
  do {
    crypto.getRandomValues(random)
    id = ((random[0] ?? 0) % 2_147_483_646) + 1
  } while (collection.some(item => item.id === id))
  return id
}

function addRule() {
  const model = settings.value
  if (!model) return
  const id = generateId(model.rules)
  model.rules.push({
    id, name: '', dimension_value_id: null, document_kind: null, min_amount_czk: null,
    steps: [{ name: '', mode: 'all', approvers: [] }],
  })
  openRuleIds.value.add(id)
}

function toggleRule(id: number) {
  if (openRuleIds.value.has(id)) openRuleIds.value.delete(id)
  else openRuleIds.value.add(id)
}

function moveRule(index: number, direction: -1 | 1) {
  const rules = settings.value?.rules
  const destination = index + direction
  const rule = rules?.[index]
  const neighbor = rules?.[destination]
  if (!rules || !rule || !neighbor) return
  rules[destination] = rule
  rules[index] = neighbor
}

function replaceRule(index: number, rule: ApprovalRule) {
  if (settings.value) settings.value.rules[index] = rule
}

function addGroup() {
  const groups = settings.value?.groups
  if (groups) groups.push({ id: generateId(groups), name: '', user_ids: [] })
}

function groupInUse(id: number): boolean {
  const model = settings.value
  if (!model) return false
  return [...(model.fallback_steps ?? []), ...model.rules.flatMap(rule => rule.steps)]
    .some(step => step.approvers.some(approver => approver.kind === 'group' && approver.id === id))
}

function addGroupMember(members: number[], event: Event) {
  const select = event.target as HTMLSelectElement
  const id = Number(select.value)
  if (id > 0 && !members.includes(id)) members.push(id)
  select.value = ''
}

function addDelegation() {
  const date = appIsoDate()
  settings.value?.delegations.push({ user_id: 0, delegate_user_id: 0, from: date, to: date })
}

function validDelegation(delegation: ApprovalDelegation): boolean {
  return delegation.user_id > 0 && delegation.delegate_user_id > 0
    && delegation.user_id !== delegation.delegate_user_id
    && delegation.from !== '' && delegation.to >= delegation.from
}

function validSteps(steps: ApprovalStep[], allowOwner: boolean): boolean {
  return steps.length > 0 && steps.every(step =>
    step.name.trim() !== '' && step.approvers.length > 0 && step.approvers.every(approver =>
      approver.kind === 'dimension_owner' ? allowOwner : !!approver.id))
}

function validRule(rule: ApprovalRule): boolean {
  return rule.name.trim() !== ''
    && (rule.min_amount_czk == null || (Number.isFinite(rule.min_amount_czk) && rule.min_amount_czk >= 0 && rule.min_amount_czk <= 999999999999.99))
    && validSteps(rule.steps, rule.dimension_value_id != null || (managedEditor.value && rule.dimension_type_id != null))
}

function validate(managed = managedEditor.value, navigate = false): boolean {
  const model = settings.value
  if (!model) return false
  validationError.value = ''
  const unboundRule = model.rules.find(rule => requiredBindings(rule).length)
  const invalidRule = model.rules.find(rule => !validRule(rule))
  if (unboundRule) {
    openRuleIds.value.add(unboundRule.id)
    validationError.value = t('flow_setup.template_bind_required')
    if (navigate) tab.value = 'rules'
  } else if (invalidRule) {
    openRuleIds.value.add(invalidRule.id)
    validationError.value = t('purchase_approval.workflow.invalid_rule')
    if (navigate) tab.value = 'rules'
  } else if (managed && !validSteps(model.fallback_steps ?? [], false)) {
    validationError.value = t('flow_setup.invalid_fallback')
    if (navigate) tab.value = 'rules'
  } else if (!managed && model.enabled && model.rules.length === 0) {
    validationError.value = t('purchase_approval.workflow.no_enabled_rules')
  } else if (model.groups.some(group => !group.name.trim() || group.user_ids.length === 0)) {
    validationError.value = t('purchase_approval.workflow.invalid_group')
    if (navigate) tab.value = 'people'
  } else if (delegationConflicts.value.size) {
    validationError.value = t('flow_setup.delegation_overlap')
    if (navigate) tab.value = 'delegations'
  } else if (!model.delegations.every(validDelegation)) {
    validationError.value = t('purchase_approval.workflow.invalid_delegation')
    if (navigate) tab.value = 'delegations'
  }
  return !validationError.value
}

function submit() {
  if (preparing.value && !settings.value?.managed) {
    if (validate(true, true)) confirmation.value = 'activate'
    return
  }
  void save()
}

async function save(action?: 'activate' | 'deactivate') {
  const model = settings.value
  if (!model || !canWrite.value || saving.value || blockDemoMutation()) return
  const managed = action === 'activate' ? true : model.managed
  if (action !== 'deactivate' && !validate(managed, true)) {
    confirmation.value = null
    return
  }
  const payload = action === 'deactivate'
    ? { ...JSON.parse(loadedInput) as PurchaseApprovalWorkflowInput, managed: false }
    : input(model, managed)
  const companyId = supplier.currentSupplierId
  const version = requestVersion
  saving.value = true
  try {
    const response = await purchaseApprovalWorkflowApi.save(payload)
    if (version !== requestVersion || companyId !== supplier.currentSupplierId) return
    remember(response)
    templateBindings.value.clear()
    if (action) {
      preparing.value = false
      tab.value = 'overview'
    } else if (tab.value === 'history') void changeTab('history')
    toast.success(t('purchase_approval.workflow.saved'))
    void count.refresh()
  } catch (e) {
    if (version !== requestVersion || companyId !== supplier.currentSupplierId) return
    validationError.value = apiErrorCode(e) === 'workflow_settings_changed'
      ? t('purchase_approval.workflow.stale_settings')
      : apiErrorMessage(e)
  } finally {
    if (version === requestVersion) {
      saving.value = false
      confirmation.value = null
    }
  }
}
</script>

<template>
  <section class="space-y-4" data-test="purchase-approval-workflow-settings">
    <p v-if="loading" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <div v-else-if="error" class="rounded-md border border-danger-300 bg-danger-50 p-4 text-sm text-danger-700" role="alert">
      <p>{{ error }}</p>
      <button type="button" class="mt-2" :class="btnOutline('neutral')" @click="load">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
        {{ t('common.refresh') }}
      </button>
    </div>
    <form v-else-if="settings" novalidate @submit.prevent="submit">
      <fieldset :disabled="saving || !canWrite" class="min-w-0 space-y-4">
        <div v-if="!managedEditor" class="rounded-lg border border-neutral-200 bg-surface p-5 space-y-3">
          <label class="inline-flex items-center gap-2 font-semibold">
            <input v-model="settings.enabled" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
            {{ t('purchase_approval.workflow.enable') }}
          </label>
          <p class="text-sm text-neutral-600">{{ t('purchase_approval.workflow.settings_intro') }}</p>
          <div v-if="canWrite" class="border-t border-neutral-200 pt-3">
            <p class="mb-2 text-sm text-neutral-600">{{ t('flow_setup.prepare_intro') }}</p>
            <button type="button" :class="btnOutline('primary')" @click="beginPreparation">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('flow_setup.prepare') }}
            </button>
          </div>
        </div>

        <div v-else class="space-y-3">
          <header class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg font-semibold">{{ t('flow_setup.title') }}</h2>
            <span class="rounded-full px-2.5 py-1 text-xs font-medium"
              :class="settings.managed ? 'bg-success-50 text-success-700' : 'bg-neutral-100 text-neutral-700'">
              {{ settings.managed ? t('flow_setup.active') : t('flow_setup.draft') }}
            </span>
          </header>
          <nav role="tablist" :aria-label="t('flow_setup.title')" class="flex flex-wrap gap-1 border-b border-neutral-200" @keydown="navigateTabs">
            <button v-for="name in tabs" :id="`${tabsId}-${name}`" :key="name" role="tab" type="button"
              :aria-selected="tab === name" :tabindex="tab === name ? 0 : -1" :aria-controls="`${tabsId}-panel`"
              class="whitespace-nowrap border-b-2 px-2 py-2 text-sm transition sm:px-4"
              :class="tab === name ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
              @click="changeTab(name)">
              {{ t(`flow_setup.tab_${name}`) }}
            </button>
          </nav>
        </div>

        <div :id="`${tabsId}-panel`" :role="managedEditor ? 'tabpanel' : undefined"
          :aria-labelledby="managedEditor ? `${tabsId}-${tab}` : undefined" class="space-y-4">
        <section v-if="managedEditor && tab === 'overview'" class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-5">
          <div class="space-y-1">
            <h3 class="font-semibold">{{ t('flow_setup.scope_title') }}</h3>
            <p class="text-sm text-neutral-600">{{ t('flow_setup.scope_hint') }}</p>
            <p class="text-sm text-neutral-600">
              {{ t('flow_setup.summary', { rules: settings.rules.length, teams: settings.groups.length, deputies: settings.delegations.length }) }}
              {{ t('flow_setup.revision', { n: settings.revision }) }}
            </p>
          </div>
          <div v-if="preparing" class="space-y-3 rounded-md border border-primary-500/30 bg-primary-50 p-4">
            <div class="space-y-1">
              <h3 class="font-semibold">{{ t('flow_setup.pick_template') }}</h3>
              <p class="text-sm text-neutral-700">{{ t('flow_setup.onboarding') }}</p>
            </div>
            <div class="grid items-end gap-3 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
              <label :class="labelClass">
                {{ t('flow_setup.template') }}
                <select v-model="template" :class="fieldClass">
                  <option v-for="name in templateKinds.filter(name => name !== 'dimensions' || settings?.dimension_types?.length)" :key="name" :value="name">
                    {{ t(`flow_setup.template_${name}`) }}
                  </option>
                </select>
              </label>
              <label v-if="template === 'limit'" :class="labelClass">
                {{ t('purchase_approval.workflow.min_amount') }}
                <input v-model.number="limit" type="number" step="0.01" min="0.01" :class="fieldClass" />
              </label>
              <label v-else-if="template === 'dimensions'" :class="labelClass">
                {{ t('flow_setup.dimension_type') }}
                <select v-model="dimensionType" :class="fieldClass">
                  <option :value="null">{{ t('purchase_approval.workflow.choose') }}</option>
                  <option v-for="type in settings.dimension_types" :key="type.id" :value="type.id">{{ type.name }}</option>
                </select>
              </label>
              <button v-if="template !== 'inherit'" type="button" :class="[btnOutline('primary'), 'justify-self-start']" @click="applyTemplate">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
                {{ t('flow_setup.apply_template') }}
              </button>
            </div>
            <p class="text-sm text-neutral-600">{{ t(`flow_setup.template_hint_${template}`) }}</p>
            <button v-if="template === 'inherit'" type="button" :class="btnOutline('primary')" @click="changeTab('rules')">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.list" /></svg>
              {{ t('flow_setup.review_rules') }}
            </button>
          </div>
          <div class="grid gap-3 border-t border-neutral-200 pt-3">
            <h3 class="font-semibold">{{ t('flow_setup.controls_title') }}</h3>
            <label class="flex items-start gap-2 text-sm">
              <input v-model="settings.exclude_self" type="checkbox" class="mt-1 rounded border-neutral-300 text-primary-600" />
              {{ t('flow_setup.exclude_self') }}
            </label>
            <label class="flex items-start gap-2 text-sm">
              <input v-model="settings.accountant_review" type="checkbox" class="mt-1 rounded border-neutral-300 text-primary-600" />
              {{ t('flow_setup.accountant_review') }}
            </label>
            <label class="flex items-start gap-2 text-sm">
              <input v-model="settings.hold_payment" type="checkbox" class="mt-1 rounded border-neutral-300 text-primary-600" />
              {{ t('flow_setup.hold_payment') }}
            </label>
            <label :class="labelClass">
              {{ t('flow_detail.batch_limit') }}
              <input type="number" step="0.01" min="0" :value="settings.batch_limit_czk ?? ''" :class="fieldClass" class="max-w-sm"
                @input="settings.batch_limit_czk = ($event.target as HTMLInputElement).value === '' ? null : ($event.target as HTMLInputElement).valueAsNumber" />
              <span class="text-xs font-normal text-neutral-600">{{ t('flow_detail.batch_help') }}</span>
            </label>
            <label :class="[labelClass, 'max-w-sm']">
              {{ t('flow_setup.credit_note_amount') }}
              <select v-model="settings.credit_note_amount" :class="fieldClass">
                <option value="signed">{{ t('flow_setup.signed_amount') }}</option>
                <option value="absolute">{{ t('flow_setup.absolute_amount') }}</option>
              </select>
            </label>
          </div>
          <div class="grid gap-3 border-t border-neutral-200 pt-3">
            <h3 class="font-semibold">{{ t('flow_setup.procurement') }}</h3>
            <label class="flex items-start gap-2 text-sm">
              <input v-model="settings.procurement_review" type="checkbox" class="mt-1 rounded border-neutral-300 text-primary-600" />
              {{ t('flow_setup.procurement_review') }}
            </label>
            <div v-if="settings.procurement_review" class="grid gap-3 lg:grid-cols-3">
              <label :class="labelClass">
                {{ t('flow_setup.procurement_budget') }}
                <input type="number" step="0.01" min="0" :value="settings.procurement_budget_czk ?? ''" :class="fieldClass"
                  @input="settings.procurement_budget_czk = Number.isFinite(($event.target as HTMLInputElement).valueAsNumber) ? ($event.target as HTMLInputElement).valueAsNumber : null" />
              </label>
              <label :class="labelClass">
                {{ t('flow_setup.procurement_qty') }}
                <input type="number" step="0.01" min="0" max="100" :value="settings.procurement_qty_tolerance ?? 0" :class="fieldClass"
                  @input="settings.procurement_qty_tolerance = ($event.target as HTMLInputElement).valueAsNumber || 0" />
              </label>
              <label :class="labelClass">
                {{ t('flow_setup.procurement_price') }}
                <input type="number" step="0.01" min="0" max="100" :value="settings.procurement_price_tolerance ?? 0" :class="fieldClass"
                  @input="settings.procurement_price_tolerance = ($event.target as HTMLInputElement).valueAsNumber || 0" />
              </label>
            </div>
          </div>
          <section v-if="canWrite" class="space-y-2 border-t border-neutral-200 pt-3">
            <h3 class="font-semibold">{{ t('flow_setup.template_transfer') }}</h3>
            <p class="text-sm text-neutral-600">{{ t('flow_setup.template_transfer_hint') }}</p>
            <div class="flex flex-wrap gap-2">
              <button type="button" :class="btnOutline('neutral')" @click="downloadTemplate">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
                {{ t('flow_setup.template_export') }}
              </button>
              <button type="button" :class="btnOutline('primary')" @click="templateFileInput?.click()">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.upload" /></svg>
                {{ t('flow_setup.template_import') }}
              </button>
              <input ref="templateFileInput" type="file" accept=".json,application/json" hidden @change="importTemplate" />
            </div>
            <p v-if="templateFileError" role="alert" class="text-sm text-danger-700">{{ templateFileError }}</p>
          </section>
          <button v-if="settings.managed && canWrite" type="button" :class="btnOutline('warning')" @click="confirmation = 'deactivate'">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('flow_setup.deactivate') }}
          </button>
        </section>

        <PurchaseIntakeAiSettings v-if="settings.managed && tab === 'overview' && canWrite" />

        <section v-if="!managedEditor || tab === 'rules'" class="rounded-lg border border-neutral-200 bg-surface p-5 space-y-3">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="space-y-1">
              <h2 class="font-semibold">{{ t('purchase_approval.workflow.rules') }}</h2>
              <p class="text-sm text-neutral-600">{{ managedEditor ? t('flow_setup.rule_order') : t('purchase_approval.workflow.rule_order_hint') }}</p>
            </div>
            <button type="button" :class="btnOutline('primary')" :disabled="settings.rules.length >= 80" @click="addRule">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('purchase_approval.workflow.add_rule') }}
            </button>
          </div>
          <p v-if="templateBindings.size" class="rounded-md bg-primary-50 px-3 py-2 text-sm text-neutral-700">
            {{ t('flow_setup.template_imported') }}
          </p>
          <p v-if="!settings.rules.length" class="text-sm text-neutral-500">{{ t('purchase_approval.workflow.empty_rules') }}</p>
          <ol v-else class="space-y-2">
            <li v-for="(rule, index) in settings.rules" :key="rule.id" class="rounded-lg border border-neutral-200">
              <div class="flex flex-wrap items-center justify-between gap-2 p-3">
                <button type="button" :aria-expanded="openRuleIds.has(rule.id)" class="inline-flex min-w-0 items-center gap-2 text-left text-sm font-semibold text-primary-700 hover:underline"
                        @click="toggleRule(rule.id)">
                  <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="openRuleIds.has(rule.id) ? ICONS.chevron : ICONS.chevronRight" />
                  </svg>
                  <span class="break-words">{{ index + 1 }}. {{ rule.name || t('purchase_approval.workflow.new_rule') }}</span>
                </button>
                <div class="flex flex-wrap gap-1">
                  <button type="button" :class="btnOutlineSm('neutral')" :disabled="index === 0" @click="moveRule(index, -1)">
                    <svg class="h-4 w-4 rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevron" /></svg>
                    {{ t('purchase_approval.workflow.move_up') }}
                  </button>
                  <button type="button" :class="btnOutlineSm('neutral')" :disabled="index === settings.rules.length - 1" @click="moveRule(index, 1)">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevron" /></svg>
                    {{ t('purchase_approval.workflow.move_down') }}
                  </button>
                  <button type="button" :class="btnOutlineSm('danger')" @click="settings.rules.splice(index, 1)">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                    {{ t('purchase_approval.workflow.remove_rule') }}
                  </button>
                </div>
              </div>
              <p v-if="managedEditor" class="px-3 pb-2 text-sm text-neutral-600">{{ ruleSummary(rule) }}</p>
              <p v-if="requiredBindings(rule).length" class="mx-3 mb-2 rounded-md bg-warning-50 px-2 py-1 text-sm text-warning-800">
                {{ requiredBindings(rule).join(' · ') }}
              </p>
              <p v-if="earlierRule(rule, index)" class="mx-3 mb-2 rounded-md bg-warning-50 px-2 py-1 text-sm text-warning-800">
                {{ t('flow_setup.shadowed_rule', { rule: earlierRule(rule, index)?.name }) }}
              </p>
              <div v-if="openRuleIds.has(rule.id)" class="space-y-3 border-t border-neutral-200 p-3">
                <PurchaseApprovalRuleEditor :model-value="rule" :users="settings.users" :groups="settings.groups"
                  :dimensions="settings.dimension_values" :document-kinds="settings.document_kinds"
                  :managed="managedEditor" :dimension-types="settings.dimension_types"
                  @update:model-value="replaceRule(index, $event)" />
              </div>
            </li>
          </ol>
        </section>

        <section v-if="managedEditor && tab === 'rules'" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-5">
          <h3 class="font-semibold">{{ t('flow_setup.fallback') }}</h3>
          <p class="text-sm text-neutral-600">{{ t('flow_setup.fallback_hint') }}</p>
          <PurchaseApprovalStepsEditor v-if="settings.fallback_steps" v-model="settings.fallback_steps"
            :users="settings.users" :groups="settings.groups" />
          <button v-else type="button" :class="btnOutline('primary')" @click="addFallback">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('purchase_approval.workflow.add_step') }}
          </button>
        </section>

        <section v-if="managedEditor && tab === 'people'" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-5">
          <h3 class="font-semibold">{{ t('flow_setup.tab_people') }}</h3>
          <p class="text-sm text-neutral-600">{{ t('flow_setup.people_hint', { n: settings.users.length }) }}</p>
          <ul v-if="ownerless.length" class="space-y-1 rounded-md border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
            <li v-for="item in ownerless" :key="item.id">
              {{ t('flow_setup.owner_missing', { dimension: `${item.type_name} · ${item.name}` }) }}
            </li>
          </ul>
        </section>

        <section v-if="!managedEditor || tab === 'people'" class="rounded-lg border border-neutral-200 bg-surface p-5 space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold">{{ t('purchase_approval.workflow.groups') }}</h2>
            <button type="button" :class="btnOutline('primary')" :disabled="settings.groups.length >= 40" @click="addGroup">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('purchase_approval.workflow.add_group') }}
            </button>
          </div>
          <p v-if="!settings.groups.length" class="text-sm text-neutral-500">{{ t('purchase_approval.workflow.empty_groups') }}</p>
          <div v-for="(group, index) in settings.groups" :key="group.id" class="rounded-md border border-neutral-200 p-3 space-y-2">
            <div class="grid items-end gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
              <label :class="labelClass">
                {{ t('purchase_approval.workflow.group_name') }}
                <input v-model.trim="group.name" type="text" maxlength="120" required :class="fieldClass" />
              </label>
              <label :class="labelClass">
                {{ t('purchase_approval.workflow.add_member') }}
                <select :class="fieldClass" :disabled="group.user_ids.length >= 40" @change="addGroupMember(group.user_ids, $event)">
                  <option value="">{{ t('purchase_approval.workflow.choose') }}</option>
                  <option v-for="user in settings.users.filter(user => !group.user_ids.includes(user.id))" :key="user.id" :value="user.id">{{ user.name }}</option>
                </select>
              </label>
              <button type="button" :class="[btnOutlineSm('danger'), 'justify-self-start']" :disabled="groupInUse(group.id)"
                      :title="groupInUse(group.id) ? t('purchase_approval.workflow.group_used') : undefined"
                      @click="settings.groups.splice(index, 1)">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                {{ t('purchase_approval.workflow.remove_group') }}
              </button>
            </div>
            <ul v-if="group.user_ids.length" class="flex flex-wrap gap-1.5">
              <li v-for="(id, memberIndex) in group.user_ids" :key="id">
                <button type="button" :class="btnOutlineSm('neutral')" :aria-label="t('purchase_approval.workflow.remove_member', { name: settings.users.find(user => user.id === id)?.name ?? id })"
                        @click="group.user_ids.splice(memberIndex, 1)">
                  {{ settings.users.find(user => user.id === id)?.name ?? t('purchase_approval.workflow.unavailable_approver', { id }) }}
                  <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
                </button>
              </li>
            </ul>
          </div>
        </section>

        <section v-if="!managedEditor || tab === 'delegations'" class="rounded-lg border border-neutral-200 bg-surface p-5 space-y-3">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="space-y-1">
              <h2 class="font-semibold">{{ t('purchase_approval.workflow.delegations') }}</h2>
              <p class="text-sm text-neutral-600">{{ t('purchase_approval.workflow.delegations_hint') }}</p>
            </div>
            <button type="button" :class="btnOutline('primary')" :disabled="settings.delegations.length >= 100" @click="addDelegation">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('purchase_approval.workflow.add_delegation') }}
            </button>
          </div>
          <p v-if="!settings.delegations.length" class="text-sm text-neutral-500">{{ t('purchase_approval.workflow.empty_delegations') }}</p>
          <div v-for="(delegation, index) in settings.delegations" :key="index"
            class="grid items-end gap-2 rounded-md border border-neutral-200 p-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(8rem,0.8fr)_minmax(8rem,0.8fr)_auto]">
            <p v-if="delegationConflicts.has(index)" class="text-sm text-warning-800 sm:col-span-full">{{ t('flow_setup.delegation_overlap') }}</p>
            <label :class="labelClass">
              {{ t('purchase_approval.workflow.delegation_user') }}
              <select v-model="delegation.user_id" required :class="fieldClass">
                <option :value="0" disabled>{{ t('purchase_approval.workflow.choose') }}</option>
                <option v-for="user in settings.users" :key="user.id" :value="user.id">{{ user.name }}</option>
              </select>
            </label>
            <label :class="labelClass">
              {{ t('purchase_approval.workflow.delegation_deputy') }}
              <select v-model="delegation.delegate_user_id" required :class="fieldClass">
                <option :value="0" disabled>{{ t('purchase_approval.workflow.choose') }}</option>
                <option v-for="user in settings.users" :key="user.id" :value="user.id" :disabled="user.id === delegation.user_id">{{ user.name }}</option>
              </select>
            </label>
            <label :class="labelClass">
              {{ t('purchase_approval.workflow.delegation_from') }}
              <input v-model="delegation.from" type="date" required :class="fieldClass" />
            </label>
            <label :class="labelClass">
              {{ t('purchase_approval.workflow.delegation_to') }}
              <input v-model="delegation.to" type="date" required :min="delegation.from || undefined" :class="fieldClass" />
            </label>
            <button type="button" :class="[btnOutlineSm('danger'), 'justify-self-start']" @click="settings.delegations.splice(index, 1)">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
              {{ t('purchase_approval.workflow.remove_delegation') }}
            </button>
          </div>
        </section>

        <PurchaseApprovalWorkflowSimulation v-if="managedEditor && tab === 'simulate' && draftPayload"
          :settings="settings" :configuration="draftPayload" :validate="() => validate(true)" :can-read-invoices="canReadInvoices" />

        <section v-if="managedEditor && tab === 'history'" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-5">
          <h3 class="font-semibold">{{ t('flow_setup.tab_history') }}</h3>
          <p v-if="historyLoading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
          <p v-else-if="historyError" role="alert" class="text-sm text-danger-700">{{ historyError }}</p>
          <p v-else-if="!history.length" class="text-sm text-neutral-600">{{ t('flow_setup.history_empty') }}</p>
          <ol v-else class="divide-y divide-neutral-200">
            <li v-for="row in history" :key="row.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-sm">
              <strong>{{ t('flow_setup.revision', { n: row.revision }) }}</strong>
              <span>{{ formatDateTime(row.created_at) }}</span>
              <span>{{ row.user_name || (row.user_id ? settings.users.find(user => user.id === row.user_id)?.name ?? `#${row.user_id}` : t('flow_setup.history_system')) }}</span>
              <span class="rounded-full bg-neutral-100 px-2 py-0.5 text-xs">{{ row.managed ? t('flow_setup.active') : t('flow_setup.legacy') }}</span>
              <button v-if="row.managed && row.configuration && settings.revision !== row.revision" type="button" class="sm:ml-auto"
                :class="btnOutlineSm('neutral')" @click="loadRevision(row)">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
                {{ t('flow_setup.use_revision') }}
              </button>
            </li>
          </ol>
        </section>
        </div>

        <p v-if="validationError" role="alert" class="rounded-md border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">{{ validationError }}</p>
        <div class="flex flex-wrap items-center gap-2">
        <button v-if="canWrite" type="submit" :class="btnFilled('primary')">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ saving ? t('common.loading') : preparing ? t('flow_setup.activate') : t('purchase_approval.workflow.save') }}
        </button>
        <button v-if="preparing" type="button" :class="btnOutline('neutral')" @click="restoreSaved">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('flow_setup.cancel_preparation') }}
        </button>
        </div>
        <p v-if="preparing" class="text-xs text-neutral-600">{{ t('flow_setup.draft_hint') }}</p>
      </fieldset>
    </form>
    <ProcurementSettings v-if="settings?.managed && tab === 'overview' && canWrite" @saved="procurementSaved" />
    <ConfirmDialog v-if="confirmation" :title="t(`flow_setup.${confirmation}`)"
      :message="t(`flow_setup.confirm_${confirmation}`)" :confirm-label="t(`flow_setup.${confirmation}`)"
      :variant="confirmation === 'deactivate' ? 'warning' : 'primary'" :busy="saving"
      @confirm="save(confirmation ?? undefined)" @cancel="!saving && (confirmation = null)" />
  </section>
</template>
