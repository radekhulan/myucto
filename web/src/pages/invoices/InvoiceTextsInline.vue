<script setup lang="ts">
// Popis faktury (#522) a interní poznámka (#389) v detailu dokladu. Mění se samostatnou
// akcí i u vystavené a zaúčtované faktury: jsou to interní texty, na PDF, do e-mailu ani
// do účetnictví nejdou. Interní poznámku detail ukáže jen se zapnutou volbou firmy.
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { invoicesApi, type Invoice } from '@/api/invoices'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilled, btnOutlineSm } from '@/components/ui/buttonStyles'

type TextField = 'invoice_description' | 'internal_note'

const props = withDefaults(defineProps<{
  invoiceId: number
  description: string | null | undefined
  internalNote?: string | null
  showInternalNote?: boolean
  canEdit: boolean
}>(), { internalNote: null, showInternalNote: false })
const emit = defineEmits<{
  saved: [invoice: Invoice]
  editing: [editing: boolean]
}>()

const { t } = useI18n()
const toast = useToast()
const editing = ref<TextField | null>(null)
const saving = ref(false)
const draft = ref('')

function start(field: TextField) {
  draft.value = (field === 'invoice_description' ? props.description : props.internalNote) ?? ''
  editing.value = field
  emit('editing', true)
}

function cancel() {
  editing.value = null
  emit('editing', false)
}

async function save() {
  const field = editing.value
  if (!field) return
  saving.value = true
  try {
    const saved = await invoicesApi.setTexts(props.invoiceId, { [field]: draft.value.trim() || null })
    editing.value = null
    emit('editing', false)
    emit('saved', saved)
    toast.success(t(field === 'invoice_description' ? 'invoice.description.saved' : 'invoice.internal_note.saved'))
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
    <div v-if="editing !== 'invoice_description'" class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
      <span v-if="description" class="text-neutral-700" data-test="invoice-description">{{ description }}</span>
      <button v-if="canEdit && !editing" type="button" class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap"
        data-test="invoice-description-edit" @click="start('invoice_description')">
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
  <div v-if="showInternalNote && (internalNote || canEdit)" class="text-sm pt-1" data-test="invoice-internal-note-block">
    <div v-if="editing !== 'internal_note'" class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
      <span class="text-xs text-neutral-500">{{ t('invoice.internal_note.label') }}:</span>
      <span v-if="internalNote" class="text-neutral-700 whitespace-pre-line" data-test="invoice-internal-note">{{ internalNote }}</span>
      <button v-if="canEdit && !editing" type="button" class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap"
        data-test="invoice-internal-note-edit" @click="start('internal_note')">
        {{ internalNote ? t('invoice.internal_note.edit') : t('invoice.internal_note.add') }}
      </button>
    </div>
    <div v-else class="flex flex-wrap items-start gap-2">
      <label :for="`invoice-internal-note-${invoiceId}`" class="sr-only">{{ t('invoice.internal_note.label') }}</label>
      <textarea :id="`invoice-internal-note-${invoiceId}`" v-model="draft" rows="3" maxlength="5000" autofocus
        data-test="invoice-internal-note-input" class="w-full sm:w-96 px-3 py-2 border border-neutral-300 rounded-md text-sm"
        @keydown.esc.prevent="cancel" />
      <div class="flex flex-wrap items-center gap-2">
        <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" :disabled="saving" @click="cancel">
          <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="button" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="saving"
          data-test="invoice-internal-note-save" @click="save">
          <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.check" /></svg>
          {{ t('common.save') }}
        </button>
      </div>
    </div>
  </div>
</template>
