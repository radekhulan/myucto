<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { companyMessageContextApi } from '@/api/companyMessageContext'
import { apiErrorMessage } from '@/api/errors'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{
  topicId: number
  messageId: number
  attachmentName: string | null
  authorType: 'client' | 'staff'
}>()
const { t } = useI18n()
const auth = useAuthStore()
const supplier = useSupplierStore()
const toast = useToast()
const busy = ref(false)
const submittedId = ref<number | null>(null)
const eligible = computed(() =>
  props.authorType === 'client' && /\.(pdf|jpg|jpeg|png|isdoc|xml|isdocx)$/i.test(props.attachmentName ?? '')
  && !auth.isClientRole && auth.canWrite('documents.messages') && auth.canWrite('documents.inbox'),
)

async function submit() {
  const { topicId, messageId } = props
  const supplierId = supplier.currentSupplierId
  busy.value = true
  try {
    const result = await companyMessageContextApi.intake(topicId, messageId)
    if (supplierId !== supplier.currentSupplierId || topicId !== props.topicId || messageId !== props.messageId) return
    submittedId.value = result.submission_id
    toast.success(t(result.duplicate ? 'company_message_context.intake_duplicate' : 'company_message_context.intake_done'))
  } catch (error) {
    if (supplierId === supplier.currentSupplierId) toast.error(apiErrorMessage(error))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <template v-if="eligible">
    <RouterLink v-if="submittedId" :to="{ name: 'purchase-invoice-submissions', query: { focus_doc: String(submittedId) } }"
      :class="btnOutlineSm('success')">
      <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.inbox" />
      </svg>
      {{ t('company_message_context.intake_open') }}
    </RouterLink>
    <button v-else type="button" :class="btnOutlineSm('neutral')" :disabled="busy" @click="submit">
      <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.inbox" />
      </svg>
      {{ t('company_message_context.intake') }}
    </button>
  </template>
</template>
