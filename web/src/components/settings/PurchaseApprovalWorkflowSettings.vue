<script setup lang="ts">
import { computed, onActivated, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import {
  purchaseApprovalWorkflowApi,
  type ApprovalDelegation,
  type ApprovalRule,
  type PurchaseApprovalWorkflowInput,
  type PurchaseApprovalWorkflowSettings,
} from '@/api/purchaseApprovalWorkflow'
import PurchaseApprovalRuleEditor from '@/components/settings/PurchaseApprovalRuleEditor.vue'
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

const canWrite = computed(() => !auth.isClientRole && auth.canWrite('settings.company.write'))
const labelClass = 'grid min-w-0 content-start gap-1 text-sm font-medium text-neutral-700'
const fieldClass = 'w-full min-w-0 h-9 rounded-md border border-neutral-300 bg-surface px-2 text-sm'

function input(model: PurchaseApprovalWorkflowSettings): PurchaseApprovalWorkflowInput {
  const { enabled, revision, rules, groups, delegations } = model
  return { enabled, revision, rules, groups, delegations }
}

async function load(): Promise<void> {
  const version = ++requestVersion
  const companyId = supplier.currentSupplierId
  settings.value = null
  validationError.value = ''
  error.value = ''
  loading.value = true
  saving.value = false
  openRuleIds.value.clear()
  try {
    const data = await purchaseApprovalWorkflowApi.get()
    if (version === requestVersion && companyId === supplier.currentSupplierId) {
      settings.value = data
      loadedInput = JSON.stringify(input(data))
    }
  } catch (e) {
    if (version === requestVersion && companyId === supplier.currentSupplierId) error.value = apiErrorMessage(e)
  } finally {
    if (version === requestVersion) loading.value = false
  }
}

watch(() => supplier.currentSupplierId, () => { void load() }, { immediate: true })
onActivated(() => {
  if (loading.value || saving.value) return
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
  return !!settings.value?.rules.some(rule => rule.steps.some(step =>
    step.approvers.some(approver => approver.kind === 'group' && approver.id === id)))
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

function validRule(rule: ApprovalRule): boolean {
  return rule.name.trim() !== '' && rule.steps.length > 0 && rule.steps.every(step =>
    step.name.trim() !== '' && step.approvers.length > 0 && step.approvers.every(approver =>
      approver.kind === 'dimension_owner' ? rule.dimension_value_id !== null : !!approver.id))
}

async function save() {
  const model = settings.value
  if (!model || !canWrite.value || saving.value || blockDemoMutation()) return
  validationError.value = ''
  const invalidRule = model.rules.find(rule => !validRule(rule))
  if (invalidRule) {
    openRuleIds.value.add(invalidRule.id)
    validationError.value = t('purchase_approval.workflow.invalid_rule')
  } else if (model.enabled && model.rules.length === 0) {
    validationError.value = t('purchase_approval.workflow.no_enabled_rules')
  } else if (model.groups.some(group => !group.name.trim() || group.user_ids.length === 0)) {
    validationError.value = t('purchase_approval.workflow.invalid_group')
  } else if (!model.delegations.every(validDelegation)) {
    validationError.value = t('purchase_approval.workflow.invalid_delegation')
  }
  if (validationError.value) return

  const companyId = supplier.currentSupplierId
  const version = requestVersion
  saving.value = true
  try {
    const response = await purchaseApprovalWorkflowApi.save(input(model))
    if (version !== requestVersion || companyId !== supplier.currentSupplierId) return
    settings.value = response
    loadedInput = JSON.stringify(input(response))
    toast.success(t('purchase_approval.workflow.saved'))
    void count.refresh()
  } catch (e) {
    if (version !== requestVersion || companyId !== supplier.currentSupplierId) return
    validationError.value = apiErrorCode(e) === 'workflow_settings_changed'
      ? t('purchase_approval.workflow.stale_settings')
      : apiErrorMessage(e)
  } finally {
    if (version === requestVersion) saving.value = false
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
    <form v-else-if="settings" @submit.prevent="save">
      <fieldset :disabled="saving || !canWrite" class="min-w-0 space-y-4">
        <div class="rounded-lg border border-neutral-200 bg-surface p-5 space-y-2">
          <label class="inline-flex items-center gap-2 font-semibold">
            <input v-model="settings.enabled" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
            {{ t('purchase_approval.workflow.enable') }}
          </label>
          <p class="text-sm text-neutral-600">{{ t('purchase_approval.workflow.settings_intro') }}</p>
        </div>

        <section class="rounded-lg border border-neutral-200 bg-surface p-5 space-y-3">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="space-y-1">
              <h2 class="font-semibold">{{ t('purchase_approval.workflow.rules') }}</h2>
              <p class="text-sm text-neutral-600">{{ t('purchase_approval.workflow.rule_order_hint') }}</p>
            </div>
            <button type="button" :class="btnOutline('primary')" :disabled="settings.rules.length >= 80" @click="addRule">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('purchase_approval.workflow.add_rule') }}
            </button>
          </div>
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
              <div v-if="openRuleIds.has(rule.id)" class="space-y-3 border-t border-neutral-200 p-3">
                <PurchaseApprovalRuleEditor :model-value="rule" :users="settings.users" :groups="settings.groups"
                  :dimensions="settings.dimension_values" :document-kinds="settings.document_kinds"
                  @update:model-value="replaceRule(index, $event)" />
              </div>
            </li>
          </ol>
        </section>

        <section class="rounded-lg border border-neutral-200 bg-surface p-5 space-y-3">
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

        <section class="rounded-lg border border-neutral-200 bg-surface p-5 space-y-3">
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

        <p v-if="validationError" role="alert" class="rounded-md border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">{{ validationError }}</p>
        <button type="submit" :class="btnFilled('primary')">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ saving ? t('common.loading') : t('purchase_approval.workflow.save') }}
        </button>
      </fieldset>
    </form>
  </section>
</template>
