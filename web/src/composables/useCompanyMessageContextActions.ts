import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { companyMessageContextApi, type CompanyMessageContextKind } from '@/api/companyMessageContext'
import { companyMessagesPath } from '@/api/companyMessages'
import { apiErrorMessage } from '@/api/errors'
import type { ActionItem } from '@/components/ui/ActionBar.vue'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

export function useCompanyMessageContextActions(
  kind: CompanyMessageContextKind,
  targetId: () => number | undefined,
  options: { conversationOnly?: boolean; onOpened?: () => void; group?: () => string } = {},
) {
  const { t } = useI18n()
  const router = useRouter()
  const auth = useAuthStore()
  const supplier = useSupplierStore()
  const toast = useToast()
  const busy = ref(false)

  async function open(requestReply: boolean) {
    const id = targetId()
    if (!id || busy.value) return
    const supplierId = supplier.currentSupplierId
    busy.value = true
    try {
      const topic = await companyMessageContextApi.find(kind, id)
      if (supplierId !== supplier.currentSupplierId || id !== targetId()) return
      if (topic.topic_id === null && !auth.canWrite('documents.messages')) {
        toast.info(t('company_message_context.no_topic'))
        return
      }
      const target = topic.topic_id === null
        ? { context_type: kind, context_id: String(id) }
        : { topic: String(topic.topic_id), archived: topic.is_archived ? '1' : undefined }
      await router.push({ path: companyMessagesPath, query: { ...target, request_reply: requestReply ? '1' : undefined } })
      options.onOpened?.()
    } catch (error) {
      if (supplierId === supplier.currentSupplierId) toast.error(apiErrorMessage(error))
    } finally {
      busy.value = false
    }
  }

  return computed<ActionItem[]>(() => {
    if (!targetId() || !auth.canRead('documents.messages')) return []
    const group = options.conversationOnly ? undefined : (options.group?.() ?? t('company_messages.title'))
    return [
      { key: 'context-conversation', label: t('company_message_context.open_topic'), icon: 'send',
        tier: 'overflow', group, disabled: busy.value, run: () => { void open(false) } },
      { key: 'context-request-reply', label: t('company_messages.expects_reply'), icon: 'bell',
        tier: 'overflow', group, disabled: busy.value, run: () => { void open(true) },
        show: !options.conversationOnly && !auth.isClientRole && auth.canWrite('documents.messages') },
    ]
  })
}
