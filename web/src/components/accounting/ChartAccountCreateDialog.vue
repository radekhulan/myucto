<script setup lang="ts">
/**
 * Založení analytiky z výběru účtu v pravidle nebo šabloně, bez odchodu z obrazovky.
 * Zakládá stejný endpoint jako účtová osnova (POST /accounting/accounts), takže platí
 * tytéž kontroly: existující syntetika, formát čísla, duplicita a právo na účetnictví.
 */
import { computed, onMounted, reactive, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import { accountingApi, type ChartAccount } from '@/api/accounting'
import { ACCOUNT_CODE_MAX, suggestAnalyticSuffix, type AnalyticPrefill } from '@/utils/analyticAccountCreate'

const props = defineProps<{
  /** Povolené syntetiky (z nabídky pole). */
  parents: ChartAccount[]
  /** Účty známé poli; náhrada, když se celou osnovu nepodaří načíst. */
  known: ChartAccount[]
  prefill: AnalyticPrefill
}>()
const emit = defineEmits<{ created: [ChartAccount]; close: [] }>()

const { t } = useI18n()
const id = useId()
const all = ref<ChartAccount[]>([...props.known])
const form = reactive({ parentCode: props.prefill.parentCode, suffix: props.prefill.suffix, name: props.prefill.name })
const saving = ref(false)
const error = ref('')

const fullCode = computed(() => {
  const suffix = form.suffix.trim()
  const prefix = `${form.parentCode}.`
  return suffix.startsWith(prefix) ? suffix : prefix + suffix
})
const duplicate = computed(() => form.suffix.trim() !== ''
  && all.value.some(a => a.account_code.toUpperCase() === fullCode.value.toUpperCase()))
const invalidCode = computed(() => form.suffix.trim() !== ''
  && (!/^[0-9A-Za-z.]+$/.test(form.suffix.trim()) || fullCode.value.length > ACCOUNT_CODE_MAX))
const canSave = computed(() => !saving.value && form.parentCode !== '' && form.suffix.trim() !== ''
  && form.name.trim() !== '' && !duplicate.value && !invalidCode.value)

function suggest(): void {
  if (form.parentCode) form.suffix = suggestAnalyticSuffix(form.parentCode, all.value)
}

onMounted(async () => {
  try {
    // I neaktivní účty: duplicitu hlídá server proti celé osnově.
    all.value = await accountingApi.listAccounts({ includeInactive: true })
  } catch {
    all.value = [...props.known]
  }
  if (!form.suffix) suggest()
})
watch(() => form.parentCode, () => { error.value = ''; suggest() })

function errorMessage(e: unknown): string {
  const response = (e as { response?: { status?: number; data?: { error?: { code?: string; message?: string } } } })?.response
  const code = response?.data?.error?.code
  if (code === 'duplicate_account' || response?.status === 409) return t('accounting.create_analytic.err_duplicate', { code: fullCode.value })
  if (code === 'not_found' || response?.status === 404) return t('accounting.create_analytic.err_parent', { parent: form.parentCode })
  if (response?.status === 403) return t('accounting.create_analytic.err_forbidden')
  return response?.data?.error?.message || t('common.error')
}

async function save(): Promise<void> {
  if (!canSave.value) return
  const parent = props.parents.find(p => p.account_code === form.parentCode)
  if (!parent) { error.value = t('accounting.create_analytic.err_parent', { parent: form.parentCode }); return }
  saving.value = true
  error.value = ''
  try {
    const account = await accountingApi.createAccount({ parent_id: parent.id, account_code: fullCode.value, name: form.name.trim() })
    emit('created', account)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

const actions = computed<DialogAction[]>(() => [
  { key: 'cancel', label: t('common.cancel'), icon: 'x', run: () => emit('close') },
  { key: 'create', label: t('accounting.create_analytic.submit'), icon: 'plus', tier: 'primary', variant: 'primary', disabled: !canSave.value, loading: saving.value, run: () => { void save() } },
])
</script>

<template>
  <Modal :title="t('accounting.create_analytic.title')" width-class="max-w-md" @close="emit('close')">
    <div class="space-y-3" data-test="create-analytic-dialog">
      <p class="text-sm text-neutral-500">{{ t('accounting.create_analytic.hint') }}</p>
      <div>
        <label :for="`${id}-parent`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.accounts.parent') }}</label>
        <select :id="`${id}-parent`" v-model="form.parentCode" data-test="create-analytic-parent"
          class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface">
          <option v-for="p in parents" :key="p.id" :value="p.account_code">{{ p.account_code }} - {{ p.name }}</option>
        </select>
      </div>
      <div>
        <label :for="`${id}-code`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.accounts.code') }}</label>
        <div class="flex h-10 border border-neutral-300 rounded-md text-sm font-mono overflow-hidden focus-within:ring-2 focus-within:ring-primary-500/40">
          <span class="flex items-center px-3 bg-neutral-50 border-r border-neutral-300 text-neutral-600 select-none" data-test="create-analytic-prefix">{{ form.parentCode }}.</span>
          <input :id="`${id}-code`" v-model="form.suffix" type="text" data-test="create-analytic-code" autocomplete="off"
            class="flex-1 min-w-0 px-3 outline-none bg-surface" :placeholder="t('accounting.accounts.code_placeholder')" />
        </div>
        <p v-if="duplicate" class="text-xs text-danger-600 mt-1" data-test="create-analytic-duplicate">{{ t('accounting.create_analytic.err_duplicate', { code: fullCode }) }}</p>
        <p v-else-if="invalidCode" class="text-xs text-danger-600 mt-1">{{ t('accounting.create_analytic.err_code', { max: ACCOUNT_CODE_MAX }) }}</p>
        <p v-else class="text-xs text-neutral-500 mt-1">{{ t('accounting.create_analytic.code_hint') }}</p>
      </div>
      <div>
        <label :for="`${id}-name`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.accounts.name') }}</label>
        <input :id="`${id}-name`" v-model="form.name" type="text" maxlength="190" data-test="create-analytic-name"
          class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface" @keydown.enter.prevent="save" />
      </div>
      <div v-if="error || duplicate" class="text-sm" role="alert">
        <p v-if="error" class="text-danger-600" data-test="create-analytic-error">{{ error }}</p>
        <RouterLink :to="{ name: 'accounting-accounts' }" target="_blank" class="text-primary-600 hover:underline text-xs" data-test="create-analytic-chart-link">
          {{ t('accounting.create_analytic.open_chart') }}
        </RouterLink>
      </div>
    </div>
    <DialogActions :actions="actions" />
  </Modal>
</template>
