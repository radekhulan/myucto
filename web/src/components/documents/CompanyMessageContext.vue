<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { companyMessageContextApi, type CompanyMessageContextRef } from '@/api/companyMessageContext'
import { ICONS } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{ topicId: number }>()
const { t } = useI18n()
const auth = useAuthStore()
const supplier = useSupplierStore()
const related = ref<CompanyMessageContextRef | null>(null)

watch([() => props.topicId, () => supplier.currentSupplierId], async ([topicId], _previous, onCleanup) => {
  let active = true
  onCleanup(() => { active = false })
  related.value = null
  try {
    const context = await companyMessageContextApi.get(topicId)
    if (active) related.value = context
  } catch {
    // Odkaz je doplněk tématu a dostupnost zdrojového dokladu se může mezitím změnit.
  }
}, { immediate: true })

const destination = computed(() => {
  if (!related.value) return null
  const { kind, target_id: id, statement_id: statementId } = related.value
  switch (kind) {
    case 'document':
      return { name: 'document-detail', params: { id } }
    case 'purchase_invoice':
      return { name: 'purchase-invoice-detail', params: { id } }
    case 'incoming_document':
      return { name: 'purchase-invoice-submissions', query: { focus_doc: String(id) } }
    case 'document_request':
      return { name: auth.isClientRole ? 'portal-document-requests' : 'document-requests', hash: `#document-request-${id}` }
    case 'bank_transaction':
      return statementId ? { name: 'bank-detail', params: { id: statementId }, query: { tx: String(id), detail: '1' } } : null
  }
})
</script>

<template>
  <RouterLink v-if="related && destination" :to="destination"
    class="inline-flex items-center gap-1.5 text-sm text-primary-700 hover:underline">
    <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
      <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" />
    </svg>
    {{ t(`company_message_context.target.${related.kind}`, { id: related.target_id }) }}
  </RouterLink>
</template>
