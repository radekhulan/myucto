<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import VatClearingPeriodsTable from './VatClearingPeriodsTable.vue'
import { vatClearingApi, type VatClearingApplied, type VatClearingPreview, type VatClearingRange } from '@/api/vatClearing'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'

/**
 * Náhled vyrovnání DPH z nálezu kontroly uzávěrky. Tentýž náhled jako v dialogu zápisu
 * podání mimo MyÚčto ({@link VatClearingPeriodsTable}); server zaúčtuje jen vybraná
 * období s doporučením `post`/`recompute` a změněný náhled odmítne (409).
 */
const props = defineProps<{ range: VatClearingRange }>()
const emit = defineEmits<{ close: []; applied: [results: VatClearingApplied[]] }>()
const { t } = useI18n()

const preview = ref<VatClearingPreview | null>(null)
const selected = ref<Record<string, boolean>>({})
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const results = ref<VatClearingApplied[] | null>(null)

async function load() {
  loading.value = true
  try {
    preview.value = await vatClearingApi.assessment(props.range)
    selected.value = Object.fromEntries(preview.value.periods.map(p => [p.period_key, p.preselected && preview.value!.can_post]))
  } catch (e) {
    error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    loading.value = false
  }
}

async function apply() {
  if (!preview.value || busy.value) return
  busy.value = true
  error.value = ''
  try {
    results.value = (await vatClearingApi.applyAssessment(props.range, selected.value, preview.value.preview_hash)).results
    emit('applied', results.value)
  } catch (e) {
    if (apiErrorCode(e) === 'preview_changed') {
      error.value = t('accounting.vat_clearing_review.preview_changed')
      await load()
    } else {
      error.value = apiErrorMessage(e, t('common.error'))
    }
  } finally {
    busy.value = false
  }
}

function resultLabel(status: string): string {
  const key = `accounting.vat_clearing_review.result.${status}`
  const label = t(key)
  return label === key ? status : label
}

const anySelected = computed(() => Object.values(selected.value).some(Boolean))
const actions = computed<DialogAction[]>(() => results.value
  ? [{ key: 'close', label: t('common.close'), icon: 'check', tier: 'primary', variant: 'primary', run: () => emit('close') }]
  : [
      { key: 'cancel', label: t('common.cancel'), icon: 'x', run: () => emit('close') },
      { key: 'apply', label: t('accounting.vat_clearing_review.apply'), icon: 'check', tier: 'primary', variant: 'success',
        show: preview.value?.can_post ?? false,
        disabled: !anySelected.value || busy.value || loading.value, loading: busy.value, run: apply },
    ])

onMounted(load)
</script>

<template>
  <Modal :title="t('accounting.vat_clearing_review.title')" width-class="max-w-5xl" @close="emit('close')">
    <div class="space-y-3 text-sm" data-testid="vat-clearing-review">
      <p class="text-neutral-600">{{ t('accounting.vat_clearing_review.intro') }}</p>
      <p v-if="loading" class="text-neutral-500">{{ t('checks.loading') }}</p>
      <VatClearingPeriodsTable v-else-if="preview && !results" v-model:selected="selected" :periods="preview.periods"
        :can-post="preview.can_post" @navigate="emit('close')" />
      <ul v-if="results" class="list-disc pl-5" role="status">
        <li v-for="r in results" :key="r.period_key">
          {{ r.period_key }}: {{ resultLabel(r.status) }}
        </li>
      </ul>
      <p v-if="error" role="alert" class="text-danger-600">{{ error }}</p>
      <DialogActions :actions="actions" />
    </div>
  </Modal>
</template>
