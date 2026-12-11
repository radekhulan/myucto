<script setup lang="ts">
/**
 * Role účtů firmy (Účetní nastavení → Role účtů): účty, které aplikace vybírá sama podle
 * role (PHM, DPH, OSS, mzdy). Ukazuje, kam role míří a zda název účtu roli odpovídá.
 * Měnit tu jde jen role z nastavení účetnictví; předkontace a mzdy mají vlastní obrazovky.
 */
import { computed, onActivated, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { accountingApi, type AccountRoleState, type ChartAccount } from '@/api/accounting'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'

defineProps<{ embedded?: boolean }>()

const { t } = useI18n()
const toast = useToast()

const roles = ref<AccountRoleState[]>([])
const accounts = ref<ChartAccount[]>([])
const loading = ref(false)
const busy = ref<string | null>(null)
const draft = ref<Record<string, string>>({})

const analytics = computed(() => accounts.value.filter(a => a.is_active && !a.is_synthetic))

async function load() {
  loading.value = true
  try {
    const [list, chart] = await Promise.all([accountingApi.getAccountRoles(), accountingApi.listAccounts()])
    roles.value = list
    accounts.value = chart
    resetDraft()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    loading.value = false
  }
}

function resetDraft() {
  draft.value = Object.fromEntries(roles.value.filter(r => r.editable).map(r => [r.key, r.accounts[0]?.account_code ?? '']))
}

async function save(role: AccountRoleState, code: string | null) {
  busy.value = role.key
  try {
    roles.value = await accountingApi.setAccountRole(role.key, code)
    resetDraft()
    toast.success(t('accounting.account_roles.saved'))
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    busy.value = null
  }
}

function roleLabel(key: string): string {
  return t(`accounting.account_roles.roles.${key}`)
}

function whereLabel(kind: AccountRoleState['kind']): string {
  return t(`accounting.account_roles.where.${kind}`)
}

function verdictClass(verdict: string): string {
  const base = 'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap'
  if (verdict === 'conflict') return `${base} bg-warning-100 text-warning-800`
  if (verdict === 'consistent') return `${base} bg-success-50 text-success-700`
  return `${base} bg-neutral-100 text-neutral-600`
}

onMounted(load)
onActivated(load)
</script>

<template>
  <div>
    <div v-if="!embedded" class="mb-4">
      <h1 class="text-2xl font-semibold">{{ t('accounting.account_roles.title') }}</h1>
    </div>
    <p class="text-sm text-neutral-500 mb-3">{{ t('accounting.account_roles.hint') }}</p>

    <div v-if="loading" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>

    <div v-else class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-neutral-50 text-xs text-neutral-500 text-left">
          <tr>
            <th class="px-3 py-2 font-medium">{{ t('accounting.account_roles.col_role') }}</th>
            <th class="px-3 py-2 font-medium">{{ t('accounting.account_roles.col_default') }}</th>
            <th class="px-3 py-2 font-medium">{{ t('accounting.account_roles.col_account') }}</th>
            <th class="px-3 py-2 font-medium">{{ t('accounting.account_roles.col_where') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="role in roles" :key="role.key" class="border-t border-neutral-100 align-top">
            <td class="px-3 py-2 font-medium text-neutral-900">{{ roleLabel(role.key) }}</td>
            <td class="px-3 py-2 font-mono text-neutral-600">{{ role.default_code }}</td>
            <td class="px-3 py-2">
              <div v-if="role.editable" class="flex flex-wrap items-center gap-2">
                <select v-model="draft[role.key]" :disabled="busy !== null"
                  class="h-8 min-w-48 max-w-72 px-2 border border-neutral-300 rounded-md text-sm">
                  <option value="">{{ t('accounting.account_roles.off') }}</option>
                  <option v-for="a in analytics" :key="a.account_code" :value="a.account_code">{{ a.account_code }} {{ a.name }}</option>
                </select>
                <button :disabled="busy !== null || draft[role.key] === (role.accounts[0]?.account_code ?? '')"
                  :class="btnFilledSm('primary')" class="whitespace-nowrap" @click="save(role, draft[role.key] || null)">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                  {{ t('common.save') }}
                </button>
                <button v-if="role.accounts.length" :disabled="busy !== null" :class="btnOutlineSm('neutral')" class="whitespace-nowrap"
                  @click="save(role, null)">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                  {{ t('accounting.account_roles.turn_off') }}
                </button>
              </div>
              <div v-for="a in role.accounts" :key="a.account_code + (a.rule_key ?? '')" class="flex flex-wrap items-center gap-2 mt-1 first:mt-0">
                <span class="font-mono">{{ a.account_code }}</span>
                <span class="text-neutral-700">{{ a.account_name }}</span>
                <span :class="verdictClass(a.verdict)">{{ t(`accounting.account_roles.verdict.${a.verdict}`) }}</span>
                <span class="text-xs text-neutral-500">{{ t(`accounting.account_roles.origin.${a.origin}`) }}</span>
              </div>
              <div v-if="!role.accounts.length" class="text-neutral-500">{{ t('accounting.account_roles.none') }}</div>
            </td>
            <td class="px-3 py-2 text-neutral-600">{{ whereLabel(role.kind) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
