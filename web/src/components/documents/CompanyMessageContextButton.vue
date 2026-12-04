<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { companyMessageContextApi, type CompanyMessageContextKind } from '@/api/companyMessageContext'
import { companyMessagesPath } from '@/api/companyMessages'
import { apiErrorMessage } from '@/api/errors'
import { ICONS, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{ kind: CompanyMessageContextKind; targetId: number; small?: boolean }>()
const emit = defineEmits<{ opened: [] }>()

const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const supplier = useSupplierStore()
const toast = useToast()
const busy = ref(false)

async function open() {
  const { kind, targetId } = props
  const supplierId = supplier.currentSupplierId
  busy.value = true
  try {
    const topic = await companyMessageContextApi.find(kind, targetId)
    if (supplierId !== supplier.currentSupplierId || kind !== props.kind || targetId !== props.targetId) return
    if (topic.topic_id === null && !auth.canWrite('documents.messages')) {
      toast.info(t('company_message_context.no_topic'))
      return
    }
    await router.push({
      path: companyMessagesPath,
      query: topic.topic_id === null
        ? { context_type: kind, context_id: String(targetId) }
        : { topic: String(topic.topic_id), archived: topic.is_archived ? '1' : undefined },
    })
    emit('opened')
  } catch (error) {
    if (supplierId === supplier.currentSupplierId) toast.error(apiErrorMessage(error))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <button v-if="auth.canRead('documents.messages')" type="button" :disabled="busy"
    :class="small ? btnOutlineSm('neutral') : btnOutline('neutral')" class="whitespace-nowrap" @click="open">
    <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
      <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.send" />
    </svg>
    {{ t('company_message_context.open_topic') }}
  </button>
</template>
