<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import DphCrossCheckDocumentLink from '@/components/reports/DphCrossCheckDocumentLink.vue'
import { apiErrorMessage } from '@/api/errors'
import { clientDocumentDicApi, type ClientDocumentDicPreview, type ClientDocumentDicRow } from '@/api/partnerIdentity'
import { formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'

/**
 * Po změně DIČ na kartě: doklady, které ještě nesou staré DIČ (Kniha DPH a KH berou DIČ
 * z dokladu). Nic se nemění samo; jedním potvrzením se DIČ přepíše na dokladech
 * v nepodaných obdobích, doklady v podaném nebo uzavřeném období zůstávají.
 */
const props = defineProps<{ clientId: number; preview: ClientDocumentDicPreview }>()
const emit = defineEmits<{ (e: 'close'): void }>()

const { t } = useI18n()
const toast = useToast()
const applying = ref(false)
const error = ref<string | null>(null)

function blockedText(d: ClientDocumentDicRow): string | null {
  if (!d.blocked_reason) return null
  if (d.blocked_reason.startsWith('filed:')) {
    return t('client.document_dic.blocked_filed', { filed: d.blocked_reason.slice('filed:'.length) })
  }
  return t('client.document_dic.blocked_period_closed')
}

async function apply(): Promise<void> {
  applying.value = true
  error.value = null
  try {
    const result = await clientDocumentDicApi.apply(props.clientId, props.preview.old_dic)
    toast.success(t('client.document_dic.updated', { count: result.updated }))
    emit('close')
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    applying.value = false
  }
}

const actions = computed<DialogAction[]>(() => [
  { key: 'keep', label: t('client.document_dic.keep'), run: () => emit('close') },
  {
    key: 'apply', label: t('client.document_dic.apply', { count: props.preview.updatable }), tier: 'primary', icon: 'check',
    show: props.preview.updatable > 0, disabled: applying.value, loading: applying.value, run: apply,
  },
])
</script>

<template>
  <Modal :title="t('client.document_dic.title')" width-class="max-w-2xl" @close="emit('close')">
    <p class="text-sm text-neutral-700">
      {{ t('client.document_dic.intro', { old: preview.old_dic, new: preview.new_dic || t('client.partner_identity.none'), count: preview.documents.length }) }}
    </p>
    <div class="mt-3 max-h-80 overflow-y-auto">
      <table class="w-full text-sm" data-test="client-document-dic-table">
        <thead>
          <tr class="text-left text-xs text-neutral-500">
            <th class="py-1 pr-3 font-medium">{{ t('client.document_dic.document') }}</th>
            <th class="py-1 pr-3 font-medium">{{ t('client.document_dic.tax_date') }}</th>
            <th class="py-1 font-medium">{{ t('client.document_dic.state') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="d in preview.documents" :key="d.source + d.invoice_id" class="border-t border-neutral-100 align-top">
            <td class="py-1.5 pr-3">
              <DphCrossCheckDocumentLink :document="{ invoice_id: d.invoice_id, source: d.source, doc_number: d.doc_number, declared: 0, counter: 0, difference: 0 }" />
              <span class="ml-1 text-xs text-neutral-500">{{ t(d.source === 'purchase' ? 'client.document_dic.purchase' : 'client.document_dic.sale') }}</span>
            </td>
            <td class="py-1.5 pr-3 whitespace-nowrap">{{ d.tax_date ? formatDate(d.tax_date) : '–' }}</td>
            <td class="py-1.5" :class="d.blocked_reason ? 'text-neutral-500' : 'text-success-700'">
              {{ blockedText(d) ?? t('client.document_dic.will_update') }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p class="mt-3 text-xs text-neutral-500">{{ t('client.document_dic.effect') }}</p>
    <p v-if="error" class="mt-2 text-sm text-danger-700">{{ error }}</p>
    <DialogActions :actions="actions" />
  </Modal>
</template>
