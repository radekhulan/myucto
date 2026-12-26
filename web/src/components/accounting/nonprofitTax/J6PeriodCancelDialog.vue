<script setup lang="ts">
import { ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import { formLabel, formTextarea } from '@/components/ui/formStyles'

/** Potvrzení zrušení záznamů uložených k období; důvod je povinný. Popis záznamu a dopady dodá volající ve slotu. */
const props = defineProps<{ count: number; busy: boolean }>()
const emit = defineEmits<{ confirm: [note: string]; cancel: [] }>()
const { t } = useI18n()
const note = ref('')
const missing = ref(false)
const field = ref<HTMLTextAreaElement | null>(null)
const errorId = useId()
function confirm() {
  if (props.busy) return
  missing.value = note.value.trim() === ''
  if (missing.value) field.value?.focus()
  else emit('confirm', note.value.trim())
}
</script>

<template>
  <ConfirmDialog data-test="period-record-cancel-dialog" variant="danger" :busy="props.busy" :title="t('nonprofitTaxPeriodRecords.list.cancelTitle')"
    :message="t('nonprofitTaxPeriodRecords.list.cancelConfirm', { count: props.count }, props.count)" :confirm-label="t('nonprofitTaxPeriodRecords.list.cancelRun')" :cancel-label="t('nonprofitTaxPeriodRecords.list.keep')"
    @confirm="confirm" @cancel="emit('cancel')">
    <slot />
    <label class="mt-3" :class="formLabel"><span>{{ t('nonprofitTaxPeriodRecords.list.reason') }}<RequiredMark /></span>
      <textarea ref="field" v-model="note" data-test="period-record-note" :aria-invalid="missing" :aria-describedby="missing ? errorId : undefined" rows="2" maxlength="500" :class="formTextarea" @input="missing = false" />
      <FieldNote :id="errorId" :error="missing ? t('nonprofitTaxPeriodRecords.list.reasonRequired') : null" />
    </label>
  </ConfirmDialog>
</template>
