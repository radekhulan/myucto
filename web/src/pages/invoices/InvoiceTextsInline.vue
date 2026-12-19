<script setup lang="ts">
// Popis faktury (#522) v detailu dokladu. Mění se samostatnou akcí i u vystavené
// a zaúčtované faktury: je to přehledový text, na PDF ani do účetnictví nejde.
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { invoicesApi, type Invoice } from '@/api/invoices'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilled, btnOutlineSm } from '@/components/ui/buttonStyles'

const props = defineProps<{
  invoiceId: number
  description: string | null | undefined
  canEdit: boolean
}>()
const emit = defineEmits<{
  saved: [invoice: Invoice]
  editing: [editing: boolean]
}>()

const { t } = useI18n()
const toast = useToast()
const editing = ref(false)
const saving = ref(false)
const draft = ref('')

function start() {
  draft.value = props.description ?? ''
  editing.value = true
  emit('editing', true)
}

function cancel() {
  editing.value = false
  emit('editing', false)
}

async function save() {
  saving.value = true
  try {
    const saved = await invoicesApi.setTexts(props.invoiceId, { invoice_description: draft.value.trim() || null })
    editing.value = false
    emit('editing', false)
    emit('saved', saved)
    toast.success(t('invoice.description.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}

defineExpose({ editing, saving })
</script>

<template>
  <div v-if="description || canEdit" class="text-sm" data-test="invoice-description-block">
    <div v-if="!editing" class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
      <span v-if="description" class="text-neutral-700" data-test="invoice-description">{{ description }}</span>
      <button v-if="canEdit" type="button" class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap"
        data-test="invoice-description-edit" @click="start">
        {{ description ? t('invoice.description.edit') : t('invoice.description.add') }}
      </button>
    </div>
    <div v-else class="flex flex-wrap items-start gap-2">
      <label :for="`invoice-description-${invoiceId}`" class="sr-only">{{ t('invoice.description.label') }}</label>
      <input :id="`invoice-description-${invoiceId}`" v-model="draft" type="text" maxlength="255" autofocus
        :placeholder="t('invoice.description.placeholder')" data-test="invoice-description-input"
        class="w-full sm:w-96 h-9 px-3 border border-neutral-300 rounded-md text-sm"
        @keydown.enter.prevent="save" @keydown.esc.prevent="cancel" />
      <div class="flex flex-wrap items-center gap-2">
        <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" :disabled="saving" @click="cancel">
          <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="button" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="saving"
          data-test="invoice-description-save" @click="save">
          <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.check" /></svg>
          {{ t('common.save') }}
        </button>
      </div>
    </div>
  </div>
</template>
